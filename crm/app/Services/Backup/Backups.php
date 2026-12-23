<?php

namespace App\Services\Backup;

use App\Models\AppSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Copies of everything the CRM can't rebuild: the database and the uploaded files, in one .tar.gz per day.
 *
 * The .env file is left out on purpose: it holds the server's passwords and the key that opens the encrypted ones,
 * so whoever gets a copy can't use them. How to restore is in crm/README.md.
 */
class Backups
{
    public const STATUS_KEY = 'backups.last';

    /** Never delete below this many copies, even if they are old. */
    private const KEEP_AT_LEAST = 3;

    private const MIN_FREE_BYTES = 1024 ** 3;

    /** Older than this means the nightly copy didn't run. */
    private const STALE_HOURS = 36;

    /**
     * @return string Name of the new file.
     */
    public function create(): string
    {
        $this->saveStatus(['running' => true]);

        try {
            $name = $this->build();
            $this->prune();
            $this->saveStatus(['running' => false, 'ok' => true, 'file' => $name, 'error' => null]);

            return $name;
        } catch (Throwable $e) {
            $this->saveStatus(['running' => false, 'ok' => false, 'error' => Str::limit($e->getMessage(), 400)]);

            throw $e;
        }
    }

    /**
     * Newest first.
     *
     * @return list<array{name: string, size: int, created_at: string}>
     */
    public function all(): array
    {
        return collect(File::glob($this->path('crm-*.tar.gz')))
            ->map(fn (string $path) => [
                'name' => basename($path),
                'size' => File::size($path),
                'created_at' => CarbonImmutable::createFromTimestamp(File::lastModified($path))->toIso8601String(),
            ])
            ->sortByDesc('name')->values()->all();
    }

    public function find(string $name): ?string
    {
        return collect($this->all())->contains('name', $name) ? $this->path($name) : null;
    }

    /**
     * @return array{running: bool, ok: ?bool, at: ?string, error: ?string, stale: bool}
     */
    public function status(): array
    {
        $status = json_decode((string) AppSetting::get(self::STATUS_KEY), true) ?: [];
        $at = isset($status['at']) ? CarbonImmutable::parse($status['at']) : null;
        $latest = $this->all()[0]['created_at'] ?? null;

        return [
            // A copy that "runs" for over an hour was cut off.
            'running' => ($status['running'] ?? false) && $at?->isAfter(now()->subHour()),
            'ok' => $status['ok'] ?? null,
            'at' => $at?->toIso8601String(),
            'error' => $status['error'] ?? null,
            'stale' => $latest === null || CarbonImmutable::parse($latest)->isBefore(now()->subHours(self::STALE_HOURS)),
        ];
    }

    public function prune(): void
    {
        $limit = now()->subDays(max(1, config('crm.backups.keep_days')));

        collect($this->all())
            ->skip(self::KEEP_AT_LEAST)
            ->filter(fn (array $b) => CarbonImmutable::parse($b['created_at'])->isBefore($limit))
            ->each(fn (array $b) => File::delete($this->path($b['name'])));
    }

    private function build(): string
    {
        File::ensureDirectoryExists($this->path(), 0700);

        if (disk_free_space($this->path()) < self::MIN_FREE_BYTES) {
            throw new RuntimeException('Queda menos de 1 GB libre en el servidor. Libera espacio y vuelve a intentarlo.');
        }

        $name = 'crm-'.now()->format('Y-m-d-His').'.tar.gz';
        $work = $this->path('tmp-'.Str::random(12));
        File::makeDirectory($work, 0700);

        try {
            $database = $this->dumpDatabase($work);
            File::put("{$work}/LEEME.txt", $this->readme($database));

            // Built under another name so a copy cut in half never looks like a good one.
            $partial = "{$work}/{$name}";
            touch($partial);
            chmod($partial, 0600);

            $folders = array_values(array_filter(['private', 'public'], fn ($dir) => File::isDirectory(storage_path("app/{$dir}"))));
            $result = Process::timeout(1800)->run([
                'tar', '-czf', $partial,
                '-C', $work, $database, 'LEEME.txt',
                '-C', storage_path(), ...array_map(fn ($dir) => "app/{$dir}", $folders),
            ]);
            // Exit code 1 is tar's warning that a file changed while it was being read.
            if ($result->exitCode() > 1) {
                throw new RuntimeException('No se pudieron comprimir los archivos: '.trim($result->errorOutput()));
            }

            File::move($partial, $this->path($name));
        } finally {
            File::deleteDirectory($work);
        }

        return $name;
    }

    private function dumpDatabase(string $dir): string
    {
        $config = $this->databaseConfig();

        if ($config['driver'] === 'sqlite') {
            DB::statement('VACUUM INTO '.DB::getPdo()->quote("{$dir}/database.sqlite"));

            return 'database.sqlite';
        }

        // The password goes in a file only this user can read, never on the command line.
        $options = "{$dir}/client.cnf";
        touch($options);
        chmod($options, 0600);
        $quote = fn (?string $value) => '"'.addcslashes((string) $value, '"\\').'"';
        File::put($options, "[client]\nuser={$quote($config['username'])}\npassword={$quote($config['password'])}\n"
            .(empty($config['unix_socket']) ? "host={$quote($config['host'])}\nport={$config['port']}\n" : "socket={$quote($config['unix_socket'])}\n"));

        $result = Process::timeout(1800)->run([
            $this->dumpBinary(), "--defaults-extra-file={$options}",
            '--single-transaction', '--quick', '--no-tablespaces', '--default-character-set=utf8mb4',
            "--result-file={$dir}/database.sql", $config['database'],
        ]);
        File::delete($options);

        if ($result->failed()) {
            throw new RuntimeException('No se pudo copiar la base de datos: '.trim($result->errorOutput()));
        }
        // The dump ends with this line; without it the copy is incomplete.
        if (! str_contains($this->tail("{$dir}/database.sql"), 'Dump completed')) {
            throw new RuntimeException('La copia de la base de datos quedó incompleta.');
        }

        return 'database.sql';
    }

    /** @return array<string, mixed> */
    protected function databaseConfig(): array
    {
        return DB::connection()->getConfig();
    }

    private function dumpBinary(): string
    {
        $finder = new ExecutableFinder;

        return config('crm.backups.dump_binary')
            ?: $finder->find('mariadb-dump', extraDirs: ['/usr/bin', '/usr/local/bin'])
            ?: $finder->find('mysqldump', extraDirs: ['/usr/bin', '/usr/local/bin'])
            ?: throw new RuntimeException('El servidor no tiene mariadb-dump ni mysqldump.');
    }

    private function tail(string $path): string
    {
        $handle = fopen($path, 'rb');
        fseek($handle, -min(filesize($path), 400), SEEK_END);
        $tail = (string) stream_get_contents($handle);
        fclose($handle);

        return $tail;
    }

    private function readme(string $database): string
    {
        return 'Copia de seguridad del CRM · '.now()->format('Y-m-d H:i')." UTC\n\n"
            ."{$database}: la base de datos completa.\n"
            ."app/: los archivos subidos al CRM (van en la carpeta storage/ del servidor).\n\n"
            ."No incluye el archivo .env. Para restaurar en otro servidor hace falta la misma APP_KEY de ese archivo.\n"
            ."Los pasos están en crm/README.md, sección «Copias de seguridad».\n";
    }

    /** @param array<string, mixed> $values */
    private function saveStatus(array $values): void
    {
        $before = json_decode((string) AppSetting::get(self::STATUS_KEY), true) ?: [];
        AppSetting::put(self::STATUS_KEY, json_encode([...$before, ...$values, 'at' => now()->toIso8601String()]));
    }

    private function path(string $file = ''): string
    {
        return rtrim(config('crm.backups.path'), '/').($file === '' ? '' : "/{$file}");
    }
}
