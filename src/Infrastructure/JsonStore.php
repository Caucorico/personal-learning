<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\Workspace;
use Atelier\Port\StateStore;
use RuntimeException;

final class JsonStore implements StateStore
{
    public function __construct(private string $dir, private array $initial)
    {
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Création du répertoire de données impossible.');
        }
    }

    public function read(): array
    {
        return $this->access(LOCK_SH, null);
    }

    public function change(callable $operation): mixed
    {
        return $this->access(LOCK_EX, $operation);
    }

    private function access(int $mode, ?callable $operation): mixed
    {
        $lock = fopen($this->dir.'/state.lock', 'c');
        if (!$lock || !flock($lock, $mode)) {
            throw new RuntimeException('Verrou du stockage indisponible.');
        }
        try {
            $file = $this->dir.'/state.json';
            $raw = is_file($file) ? file_get_contents($file) : null;
            $state = $raw === null ? $this->initial : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $previous = $state;
            Workspace::restoreMessageChannels($state);
            if ($operation === null) {
                return $state;
            }
            $result = $operation($state);
            if ($raw !== null && $state === $previous) {
                return $result;
            }
            $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== $raw) {
                $tmp = tempnam($this->dir, 'commit-');
                try {
                    if ($tmp === false || file_put_contents($tmp, $encoded) !== strlen($encoded) || !rename($tmp, $file)) {
                        throw new RuntimeException('Écriture atomique impossible.');
                    }
                } finally {
                    if ($tmp && is_file($tmp)) {
                        unlink($tmp);
                    }
                }
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }
}
