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
use RuntimeException;

final class MariaDbAdvisoryLock
{
    private bool $acquired = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $name,
        private readonly int $timeoutSeconds,
    ) {
        if ($name === '' || strlen($name) > 64 || $timeoutSeconds < 0) {
            throw new RuntimeException('The advisory lock configuration is invalid.');
        }
    }

    public function acquire(): void
    {
        if ($this->acquired) {
            throw new RuntimeException('The advisory lock is already held.');
        }

        $statement = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout_seconds) AS lock_result');
        $statement->bindValue(':lock_name', $this->name, PDO::PARAM_STR);
        $statement->bindValue(':timeout_seconds', $this->timeoutSeconds, PDO::PARAM_INT);
        $statement->execute();
        $result = $statement->fetchColumn();

        if ((string) $result !== '1') {
            throw new RuntimeException('The database migration lock could not be acquired.');
        }

        $this->acquired = true;
    }

    public function release(): void
    {
        if (!$this->acquired) {
            return;
        }

        try {
            $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $statement->execute(['lock_name' => $this->name]);
            $result = $statement->fetchColumn();
            if ((string) $result !== '1') {
                throw new RuntimeException('The database migration lock could not be released.');
            }
        } finally {
            $this->acquired = false;
        }
    }
}
