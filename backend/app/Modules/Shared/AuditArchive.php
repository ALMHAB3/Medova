<?php

namespace App\Modules\Shared;

use JsonException;
use SensitiveParameter;

/**
 * The copies of the audit: numbered files that are compressed and then encrypted with a key of their own. Beside each lies a
 * manifest with its checksum and the hash of the manifest before it, so a file that is missing or changed breaks the chain. The
 * encrypted part is bound to what the manifest says about it. Names and manifests hold nothing about a person.
 */
final class AuditArchive
{
    private readonly string $directory;

    private readonly string $key;

    /** @var array<string, string> by their ids: the present key and earlier ones */
    private readonly array $keys;

    /** @throws AuditArchiveError if a key or the directory is not fit for it */
    public function __construct()
    {
        $this->key = self::key((string) config('medova.audit.archive_key'));
        $keys = [$this->key, ...array_map(self::key(...), config('medova.audit.previous_archive_keys'))];
        $this->keys = array_combine(array_map(self::keyId(...), $keys), $keys);
        $this->directory = self::directory();
    }

    /** Before writing: makes the directory for the owner of the process alone, or refuses one that others can open. Reading needs neither. */
    public function prepare(): void
    {
        clearstatcache();

        if (! file_exists($this->directory)) {
            if (! @mkdir($this->directory, 0700, true) || ! self::sync(dirname($this->directory))) {
                throw new AuditArchiveError('The directory AUDIT_ARCHIVE_PATH cannot be made.');
            }
        } elseif (! is_dir($this->directory) || (fileperms($this->directory) & 0077) !== 0) {
            throw new AuditArchiveError('AUDIT_ARCHIVE_PATH must be a directory that only its owner can open (0700).');
        }
    }

    /**
     * Writes the file that app.plan_audit_export planned, or writes it again, and returns the hash of its manifest once both are
     * on the disk and have been read back.
     *
     * @param  object  $plan  a row of audit_progress
     * @param  list<string>  $entries
     */
    public function write(object $plan, array $entries): string
    {
        $name = self::plannedName($plan);
        $about = [
            'format' => 1,
            'number' => $plan->number + 1,
            'after' => [$plan->transaction_id, $plan->entry_id],
            'through' => [$plan->planned_transaction_id, $plan->planned_entry_id],
            'entries' => $plan->planned_entries,
            'planned_at' => $plan->planned_at,
            'key' => self::keyId($this->key),
            'previous' => $plan->manifest_hash,
        ];
        $header = json_encode($about, JSON_THROW_ON_ERROR);
        [$state, $nonce] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
        $bytes = "$header\n$nonce".sodium_crypto_secretstream_xchacha20poly1305_push($state, gzencode(implode("\n", $entries)), $header, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

        $file = "$this->directory/$name";
        $this->put($file, $bytes);
        $this->put(self::manifestOf($file), json_encode($about + ['sha256' => hash('sha256', $bytes)], JSON_THROW_ON_ERROR));

        if ($this->read($file)[1] !== $entries) {
            throw new AuditArchiveError("$name was not written as it should be.");
        }

        return hash_file('sha256', self::manifestOf($file));
    }

    /**
     * Refuses to go on from a position that this archive does not have, or that it has passed: then the database was restored from
     * an older backup, or this is another directory. What is here may be the only copy.
     */
    public function ensureItEndsAt(object $progress): void
    {
        $files = $this->files();
        $last = $progress->number > 0 ? $files[$progress->number] ?? null : null;

        if ($progress->number > 0 && ($last === null || ! is_file(self::manifestOf($last)) || hash_file('sha256', self::manifestOf($last)) !== $progress->manifest_hash)) {
            throw new AuditArchiveError(sprintf('File %010d, the last one that the database knows, is not in the archive.', $progress->number));
        }
        foreach ($files as $number => $file) {
            if ($number > $progress->number && basename($file) !== self::plannedName($progress)) {
                throw new AuditArchiveError(sprintf('The archive has file %010d, which the database does not know.', $number));
            }
        }
    }

    /** @return array<int, string> by their numbers: every file that has one, or whose manifest is there */
    public function files(): array
    {
        $files = [];

        if (! is_dir($this->directory)) {
            return [];
        }
        foreach (scandir($this->directory) as $name) {
            if (preg_match('/^((\d{10})_[^.]+\.jsonl\.gz\.enc)(\.manifest\.json)?$/D', $name, $part) === 1) {
                if (($files[(int) $part[2]] ??= "$this->directory/$part[1]") !== "$this->directory/$part[1]") {
                    throw new AuditArchiveError("The archive has two files with the number $part[2].");
                }
            }
        }

        return $files;
    }

    /**
     * What the manifest says, and the entries.
     *
     * @return array{array<string, mixed>, list<string>}
     *
     * @throws AuditArchiveError if anything about the file is not as it was written
     */
    public function read(string $file): array
    {
        $name = basename($file);

        if (! is_file($file) || ! is_file(self::manifestOf($file))) {
            throw new AuditArchiveError("$name or its manifest is missing.");
        }
        $bytes = file_get_contents($file);
        [$header, $rest] = explode("\n", $bytes, 2) + [1 => ''];

        try {
            $manifest = json_decode(file_get_contents(self::manifestOf($file)), true, flags: JSON_THROW_ON_ERROR);
            $about = json_decode($header, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new AuditArchiveError("$name or its manifest cannot be read.");
        }
        if (! is_array($manifest) || ! is_array($about) || ! is_int($about['number'] ?? null) || ! is_string($about['key'] ?? null) || $manifest !== $about + ['sha256' => hash('sha256', $bytes)] || ! str_starts_with($name, sprintf('%010d_', $about['number']))) {
            throw new AuditArchiveError("$name does not fit its manifest.");
        }
        $key = $this->keys[$about['key']] ?? throw new AuditArchiveError("$name was encrypted with a key that is not configured.");
        $length = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
        $opened = false;

        if (strlen($rest) >= $length + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($rest, 0, $length), $key);
            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, substr($rest, $length), $header);
        }
        if ($opened === false || $opened[1] !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
            throw new AuditArchiveError("$name was changed.");
        }
        $entries = explode("\n", gzdecode($opened[0]));

        if (count($entries) !== $about['entries']) {
            throw new AuditArchiveError("$name does not have as many entries as it says.");
        }

        return [$manifest, $entries];
    }

    public static function manifestOf(string $file): string
    {
        return "$file.manifest.json";
    }

    /** The same each time the same plan is carried out. Null if nothing is planned. */
    private static function plannedName(object $plan): ?string
    {
        return $plan->planned_at === null ? null : sprintf('%010d_%s-%s_%s.jsonl.gz.enc',
            $plan->number + 1, $plan->transaction_id, $plan->planned_transaction_id, date('Ymd\THis\Z', strtotime($plan->planned_at)));
    }

    /** Under another name first, so that a file under its own name is whole. Then it is on the disk, and so is its name. */
    private function put(string $path, string $bytes): void
    {
        $temporary = $this->directory.'/.'.basename($path).'.tmp';
        $umask = umask(0077);

        try {
            $written = ($file = @fopen($temporary, 'w')) !== false && @fwrite($file, $bytes) === strlen($bytes) && fsync($file) && fclose($file)
                && @rename($temporary, $path) && self::sync($this->directory);
        } finally {
            umask($umask);
        }
        if (! $written) {
            throw new AuditArchiveError(basename($path).' could not be written.');
        }
    }

    /** The names in a directory are safe only once it is on the disk itself. */
    private static function sync(string $directory): bool
    {
        return ($handle = @fopen($directory, 'r')) !== false && fsync($handle) && fclose($handle);
    }

    /** Never where the application, and so perhaps the web server, has its files. */
    private static function directory(): string
    {
        $path = (string) config('medova.audit.archive_path');

        if (! str_starts_with($path, '/')) {
            throw new AuditArchiveError('AUDIT_ARCHIVE_PATH must be an absolute path.');
        }
        for ($existing = $path; ! file_exists($existing); $existing = dirname($existing));
        if (str_contains($path, '/..') || str_starts_with(realpath($existing).'/', realpath(base_path()).'/')) {
            throw new AuditArchiveError('AUDIT_ARCHIVE_PATH must be outside the application.');
        }

        return rtrim($path, '/');
    }

    private static function key(#[SensitiveParameter] string $value): string
    {
        $key = self::decoded($value);

        if ($key === null) {
            throw new AuditArchiveError('AUDIT_ARCHIVE_KEY must be 32 random bytes, as base64:...');
        }
        // Whoever has the key of the application must not be able to read or forge the archive.
        foreach ([config('app.key'), ...config('app.previous_keys')] as $other) {
            if ($key === self::decoded((string) $other)) {
                throw new AuditArchiveError('AUDIT_ARCHIVE_KEY must not be APP_KEY.');
            }
        }

        return $key;
    }

    private static function decoded(#[SensitiveParameter] string $value): ?string
    {
        $key = base64_decode(preg_replace('/^base64:/', '', $value), true);

        return $key !== false && strlen($key) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES ? $key : null;
    }

    /** Tells which key a file needs, and nothing about the key. */
    private static function keyId(#[SensitiveParameter] string $key): string
    {
        return sodium_bin2hex(substr(sodium_crypto_generichash('medova.audit-archive', $key), 0, 8));
    }
}
