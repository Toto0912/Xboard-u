<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Serialize reading and publishing one node's roster across panel processes. */
final class NodeRosterLock
{
    public static function run(int $id, Closure $publish): bool
    {
        $db = DB::connection();
        $name = 'xboard:roster:'.sha1($db->getDatabaseName().':'.$db->getTablePrefix().':'.$id);
        switch ($db->getDriverName()) {
            case 'mysql':
                // Keep the same physical connection for acquire and release. No lease can
                // expire while a filter is slow; the server releases the lock on disconnect.
                $pdo = $db->getPdo();
                $lock = $pdo->prepare('SELECT GET_LOCK(?, -1)');
                $lock->execute([$name]);
                if ((int) $lock->fetchColumn() !== 1) {
                    throw new RuntimeException("Could not acquire roster lock for node $id");
                }
                $lock->closeCursor();
                try {
                    return $publish();
                } finally {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
                }
            case 'pgsql':
                return $db->transaction(function () use ($db, $name, $publish) {
                    // A waiting transaction must see commits made while it was waiting.
                    if ($db->transactionLevel() === 1) {
                        $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                    }
                    $db->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$name], false);
                    return $publish();
                });
            case 'sqlite':
                $database = $db->getDatabaseName();
                if ($database === ':memory:') return $publish();
                // Keep the sidecar on the same volume as the database. Never unlink a
                // lock file on release: waiting publishers must keep using the same inode.
                $path = realpath($database);
                if ($path === false) throw new RuntimeException('Cannot resolve SQLite database for roster lock');
                $file = fopen($path.".roster-$id.lock", 'c');
                if (!$file) throw new RuntimeException("Cannot open roster lock for node $id");
                try {
                    if (!flock($file, LOCK_EX)) throw new RuntimeException("Cannot lock roster for node $id");
                    return $publish();
                } finally {
                    fclose($file);
                }
            default:
                // Other database drivers serialize on the node in a post-commit transaction.
                return $db->transaction(function () use ($id, $publish) {
                    \App\Models\Server::query()->lockForUpdate()->find($id, ['id']);
                    return $publish();
                });
        }
    }
}
