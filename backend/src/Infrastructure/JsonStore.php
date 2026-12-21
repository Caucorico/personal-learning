<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\{Prompts, Workspace};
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

    private function modelBodyPath(string $call, string $part): string
    {
        if (!preg_match('/^[a-f0-9]{16}$/D',$call) || !in_array($part,['request','response'],true)) {
            throw new \InvalidArgumentException('Référence de trace IA invalide.');
        }
        return $this->dir.'/model-traces/'.$call.'.'.$part;
    }

    public function writeModelBody(string $call, string $part, string $body): void
    {
        $path = $this->modelBodyPath($call,$part);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir,0770,true) && !is_dir($dir)) {
            throw new RuntimeException('Création du répertoire des traces IA impossible.');
        }
        self::replaceFile($path,$body);
    }

    public function modelBodies(string $call): array
    {
        $bodies = [];
        foreach (['request','response'] as $part) {
            $path = $this->modelBodyPath($call,$part);
            $bodies[$part] = is_file($path) ? file_get_contents($path) : null;
            if ($bodies[$part] === false) {
                throw new RuntimeException('Lecture de la trace IA impossible.');
            }
        }
        return $bodies;
    }

    private static function replaceFile(string $path, string $data): void
    {
        $tmp = tempnam(dirname($path), 'commit-');
        try {
            if ($tmp === false || file_put_contents($tmp,$data) !== strlen($data) || !rename($tmp,$path)) {
                throw new RuntimeException('Écriture atomique impossible.');
            }
        } finally {
            if ($tmp && is_file($tmp)) {
                unlink($tmp);
            }
        }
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
            Prompts::restore($state);
            if ($operation === null) {
                return $state;
            }
            $result = $operation($state);
            Prompts::restore($state);
            if ($raw !== null && $state === $previous) {
                return $result;
            }
            $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== $raw) {
                self::replaceFile($file,$encoded);
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }
}
