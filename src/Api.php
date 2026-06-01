<?php

declare(strict_types=1);

namespace InstantRESTApi;

/**
 * InstantRESTApi – standalone version (no CodeIgniter dependency)
 * Requires PHP 8.1+ and PDO with the MySQL driver.
 */
class Api
{
    /** Fields of the table currently being acted upon */
    private array $fields = [];

    /** All table names in the connected database */
    private readonly array $tables;

    // -----------------------------------------------------------------------
    // Bootstrap
    // -----------------------------------------------------------------------

    public function __construct(private readonly \PDO $db)
    {
        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_OBJ);

        // Sync server timezone with PHP's
        $this->db->exec("SET time_zone='" . date('P') . "'");

        $this->tables = $this->listTables();
    }

    /**
     * Entry point called by the router.
     * $method    : GET | POST | PUT | DELETE
     * $table     : first URI segment after /api/
     * $id        : optional second segment
     * $relations : optional third segment (comma-separated table names)
     */
    public function handle(string $method, string $table, string $id = '', string $relations = ''): void
    {
        if ($table === '') {
            $this->fail('Bad Request', 400);
            return;
        }

        if (!in_array($table, $this->tables, strict: true)) {
            $this->fail('Not Found', 404);
            return;
        }

        $this->fields = $this->getFieldNames($table);

        if ($this->fields === []) {
            $this->fail('Method Not Allowed', 405);
            return;
        }

        match ($method) {
            'GET'    => $this->restGet($table, $id, $relations),
            'POST'   => $this->restPost($table),
            'PUT'    => $this->restPut($table, $id),
            'DELETE' => $this->restDelete($table, $id),
            default  => $this->fail('Method Not Allowed', 405),
        };
    }

    // -----------------------------------------------------------------------
    // REST verbs
    // -----------------------------------------------------------------------

    private function restGet(string $object, string $id = '', string $relations = ''): void
    {
        $pk   = $this->primaryKey($object);
        $sql  = "SELECT * FROM `{$object}` WHERE 1=1";
        $bind = [];

        foreach ($_GET as $key => $value) {
            $key = (string) $key;

            if (in_array($key, $this->fields, strict: true)) {
                $sql   .= " AND `{$object}`.`{$key}` = ?";
                $bind[] = $value;
                continue;
            }

            if (str_ends_with($key, '_like')) {
                $col = substr($key, 0, -5);
                if (in_array($col, $this->fields, strict: true)) {
                    $sql   .= " AND `{$object}`.`{$col}` LIKE ?";
                    $bind[] = "%{$value}%";
                }
                continue;
            }

            if (str_ends_with($key, '_orderby')) {
                $col = substr($key, 0, -8);
                $dir = strtoupper($value) === 'DESC' ? 'DESC' : 'ASC';
                if (in_array($col, $this->fields, strict: true)) {
                    $sql .= " ORDER BY `{$object}`.`{$col}` {$dir}";
                }
            }
        }

        if ($id !== '' && strtolower($id) !== 'all') {
            $sql   .= " AND `{$object}`.`{$pk}` = ?";
            $bind[] = (int) $id;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        $return = new \stdClass();
        foreach ($rows as $row) {
            foreach (explode(',', $relations) as $relation) {
                $relation = trim($relation);
                if ($relation === '') {
                    continue;
                }
                if (in_array($relation, $this->tables, strict: true) && !empty($row->$relation)) {
                    $row->$relation = $this->fetchRelation($relation, $row->$relation);
                }
            }
            $return->{$row->{$pk}} = $row;
        }

        $this->respond(
            ($id === '' || strtolower($id) === 'all') ? $return : ($return->$id ?? null)
        );
    }

    private function restPost(string $object): void
    {
        $request = $this->jsonBody();
        $data    = $this->filterFields($request);

        if ($data === []) {
            $this->fail('Bad Request', 400);
            return;
        }

        $cols  = implode(', ', array_map(fn(string $c) => "`{$c}`", array_keys($data)));
        $marks = implode(', ', array_fill(0, count($data), '?'));

        $this->db->prepare("INSERT INTO `{$object}` ({$cols}) VALUES ({$marks})")
                 ->execute(array_values($data));

        $pk  = $this->primaryKey($object);
        $row = $this->db->query(
            "SELECT * FROM `{$object}` WHERE `{$pk}` = " . (int) $this->db->lastInsertId()
        )->fetch();

        $this->respond($row, 201);
    }

    private function restPut(string $object, string $id): void
    {
        if ($id === '') {
            $this->fail('Bad Request', 400);
            return;
        }

        $pk = $this->primaryKey($object);

        $check = $this->db->prepare("SELECT 1 FROM `{$object}` WHERE `{$pk}` = ?");
        $check->execute([(int) $id]);
        if (!$check->fetch()) {
            $this->fail('Not Found', 404);
            return;
        }

        $data = $this->filterFields($this->jsonBody());

        if ($data === []) {
            $this->fail('Bad Request', 400);
            return;
        }

        $set = implode(', ', array_map(fn(string $c) => "`{$c}` = ?", array_keys($data)));
        $this->db->prepare("UPDATE `{$object}` SET {$set} WHERE `{$pk}` = ?")
                 ->execute([...array_values($data), (int) $id]);

        $row = $this->db->query(
            "SELECT * FROM `{$object}` WHERE `{$pk}` = " . (int) $id
        )->fetch();

        $this->respond($row);
    }

    private function restDelete(string $object, string $id): void
    {
        if ($id === '') {
            $this->fail('Bad Request', 400);
            return;
        }

        $pk   = $this->primaryKey($object);
        $stmt = $this->db->prepare("DELETE FROM `{$object}` WHERE `{$pk}` = ?");
        $stmt->execute([(int) $id]);

        if ($stmt->rowCount() === 0) {
            $this->fail('Not Found', 404);
            return;
        }

        $this->respond([$pk => $id]);
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /**
     * Return only the fields from a JSON body that exist in the current table.
     */
    private function filterFields(object $request): array
    {
        $data = [];
        foreach ($this->fields as $field) {
            if (property_exists($request, $field)) {
                $data[$field] = $request->{$field};
            }
        }
        return $data;
    }

    /** Fetch a single related row by its primary key (used for eager-loading). */
    private function fetchRelation(string $table, mixed $fkValue): mixed
    {
        $pk   = $this->primaryKey($table);
        $stmt = $this->db->prepare("SELECT * FROM `{$table}` WHERE `{$pk}` = ?");
        $stmt->execute([(int) $fkValue]);
        return $stmt->fetch() ?: null;
    }

    private function primaryKey(string $table): string
    {
        $stmt = $this->db->query("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'");
        $row  = $stmt->fetch();
        return $row ? $row->Column_name : 'id';
    }

    private function listTables(): array
    {
        return $this->db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) ?: [];
    }

    private function getFieldNames(string $table): array
    {
        return array_column(
            $this->db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(\PDO::FETCH_ASSOC),
            'Field'
        );
    }

    private function jsonBody(): object
    {
        $raw = file_get_contents('php://input');
        return json_decode($raw ?: '{}') ?: new \stdClass();
    }

    // -----------------------------------------------------------------------
    // Response helpers
    // -----------------------------------------------------------------------

    private function respond(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function fail(string $message, int $status = 400): void
    {
        $this->respond(['status' => $status, 'error' => $message], $status);
    }
}
