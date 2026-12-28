<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Database;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use PDO;
use Throwable;

final class TransactionRunner
{
    /**
     * @template TResult
     * @param callable(PDO): TResult $operation
     * @return TResult
     */
    public function run(PDO $pdo, callable $operation): mixed
    {
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $result = $operation($pdo);
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        }
    }
}
