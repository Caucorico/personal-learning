<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony;

use Closure;
use RuntimeException;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\Filesystem\Filesystem;

final class AppSecret implements EnvVarProcessorInterface
{
    public function __construct(private string $dataDir) {}

    public static function getProvidedTypes(): array
    {
        return ['atelier_secret' => 'string'];
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): string
    {
        $configured = $getEnv($name);
        if ($configured !== '') {
            return $configured;
        }

        $filesystem = new Filesystem();
        $filesystem->mkdir($this->dataDir, 0770);
        $path = $this->dataDir.'/.symfony-secret';
        $mask = umask(0077);
        try {
            $lock = fopen($path.'.lock', 'c');
            if ($lock === false) {
                throw new RuntimeException('Verrou du secret Symfony indisponible.');
            }
            try {
                if (!flock($lock, LOCK_EX)) {
                    throw new RuntimeException('Verrou du secret Symfony indisponible.');
                }
                if (!is_file($path)) {
                    $filesystem->dumpFile($path, bin2hex(random_bytes(32)));
                }
                $secret = file_get_contents($path);
                if ($secret === false || $secret === '') {
                    throw new RuntimeException('Lecture du secret Symfony impossible.');
                }

                return $secret;
            } finally {
                fclose($lock);
            }
        } finally {
            umask($mask);
        }
    }
}
