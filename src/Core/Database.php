<?php

declare(strict_types=1);

namespace Keepnew\Core;

/**
 * Fine surcouche PDO — requêtes PRÉPARÉES exclusivement.
 *
 * Interdit implicite : aucune méthode n'accepte de SQL concaténé avec des
 * données utilisateur. On passe toujours par des marqueurs nommés (:x) et un
 * tableau de paramètres. C'est le seul point d'accès à la base du projet.
 */
final class Database
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Construit l'instance depuis la configuration (DSN MySQL, utf8mb4).
     */
    public static function fromConfig(Config $config): self
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            (string) $config->get('db.host', '127.0.0.1'),
            (string) $config->get('db.port', '3306'),
            (string) $config->get('db.name', ''),
            (string) $config->get('db.charset', 'utf8mb4'),
        );

        $pdo = new \PDO(
            $dsn,
            (string) $config->get('db.user', ''),
            (string) $config->get('db.password', ''),
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false, // vraies requêtes préparées
                \PDO::ATTR_STRINGIFY_FETCHES => false,
            ],
        );

        return new self($pdo);
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /**
     * Exécute une requête préparée et renvoie le statement.
     *
     * @param array<string, mixed> $params
     */
    public function run(string $sql, array $params = []): \PDOStatement
    {
        [$sql, $params] = self::expandRepeatedPlaceholders($sql, $params);
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * Les vraies requêtes préparées (ATTR_EMULATE_PREPARES = false) refusent
     * qu'un même paramètre nommé apparaisse deux fois (« SQLSTATE[HY093]:
     * Invalid parameter number ») : la recherche de la liste Clients, qui
     * cherche « :q » dans le nom, le prénom et l'e-mail, plantait ainsi à
     * chaque saisie. Chaque répétition reçoit ici son propre nom.
     *
     * @param array<int|string, mixed> $params
     * @return array{0:string, 1:array<int|string, mixed>}
     */
    public static function expandRepeatedPlaceholders(string $sql, array $params): array
    {
        if ($params === [] || array_is_list($params)) {
            return [$sql, $params];
        }
        $seen = [];
        $sql = (string) preg_replace_callback(
            '/(?<![:\w]):([A-Za-z_]\w*)/',
            static function (array $m) use (&$seen, &$params): string {
                $name = $m[1];
                $key = array_key_exists($name, $params) ? $name : (array_key_exists(':' . $name, $params) ? ':' . $name : null);
                if ($key === null) {
                    return $m[0];
                }
                $seen[$name] = ($seen[$name] ?? 0) + 1;
                if ($seen[$name] === 1) {
                    return $m[0];
                }
                $alias = $name . '__' . $seen[$name];
                $params[$alias] = $params[$key];

                return ':' . $alias;
            },
            $sql,
        );

        // Un paramètre fourni mais absent de la requête est refusé de la même
        // façon (« parameter was not defined ») : on l'écarte.
        foreach (array_keys($params) as $key) {
            if (is_string($key) && !isset($seen[ltrim($key, ':')]) && !str_contains($key, '__')) {
                unset($params[$key]);
            }
        }

        return [$sql, $params];
    }

    /**
     * Renvoie toutes les lignes.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * Renvoie la première ligne ou null.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Renvoie une valeur scalaire (première colonne de la première ligne).
     *
     * @param array<string, mixed> $params
     */
    public function scalar(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Insère une ligne à partir d'un tableau colonne => valeur ; renvoie l'ID.
     *
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            '`' . implode('`, `', $columns) . '`',
            implode(', ', $placeholders),
        );

        $this->run($sql, $data);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Exécute un bloc dans une transaction ; rollback automatique en cas d'erreur.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        // Déjà dans une transaction : on s'y joint (elle validera ou annulera
        // le tout).
        if ($this->pdo->inTransaction()) {
            return $callback($this);
        }
        $this->pdo->beginTransaction();
        try {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
