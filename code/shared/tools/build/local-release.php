<?php

declare(strict_types=1);

final class LocalRelease
{
    private string $componentDirectory;
    private string $versionDirectory;
    private string $version;
    private string $component;
    private string $commit;
    private string $tag;
    private string $sourceTime;
    private bool $prerelease;
    private string $notesPath;
    /** @var resource|null */
    private $lock = null;
    private bool $published = false;
    private bool $completingFirmware = false;

    public function __construct(
        string $repository,
        string $component,
        string $version,
        string $commit,
        ?string $notesPath = null,
        private readonly ?string $preparedFirmwareHash = null,
        bool $workingTree = false,
        string $target = 'h707',
    ) {
        if ($component !== 'tracker') {
            throw new InvalidArgumentException('This release helper only supports the tracker.');
        }
        if ($target !== 'h707') {
            throw new InvalidArgumentException('This release helper only supports the h707 tracker.');
        }
        if (preg_match('/\A(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $version, $versionParts) !== 1) {
            throw new InvalidArgumentException('Version must be SemVer without a leading v.');
        }
        if (isset($versionParts[4])) {
            foreach (explode('.', $versionParts[4]) as $identifier) {
                if (preg_match('/\A[0-9]+\z/D', $identifier) === 1 && strlen($identifier) > 1 && $identifier[0] === '0') {
                    throw new InvalidArgumentException('Numeric prerelease identifiers must not have leading zeroes.');
                }
            }
        }
        if (preg_match('/\A[0-9a-fA-F]{40}\z/D', $commit) !== 1) {
            throw new InvalidArgumentException('Commit must be a full 40-character hexadecimal ID.');
        }

        $root = realpath($repository);
        if ($root === false || !is_dir($root) || is_link($repository)) {
            throw new RuntimeException('Repository root is missing or is a symlink.');
        }
        $gitRoot = trim($this->runGit($root, ['rev-parse', '--show-toplevel']));
        if (realpath($gitRoot) !== $root) {
            throw new RuntimeException('The supplied directory is not the Git repository root.');
        }
        $resolvedCommit = strtolower(trim($this->runGit($root, ['rev-parse', '--verify', $commit . '^{commit}'])));
        $commit = strtolower($commit);
        if ($resolvedCommit !== $commit) {
            throw new RuntimeException('The requested commit does not resolve to that local commit.');
        }
        $epoch = trim($this->runGit($root, ['show', '-s', '--format=%ct', $commit]));
        if (preg_match('/\A[0-9]+\z/D', $epoch) !== 1) {
            throw new RuntimeException('The commit timestamp is invalid.');
        }

        $this->component = $component;
        $this->version = $version;
        $this->commit = $commit;
        $this->tag = $component . '-' . $target . '-v' . $version;
        $this->sourceTime = gmdate('Y-m-d\TH:i:s.000\Z', (int) $epoch);
        $this->prerelease = isset($versionParts[4]) && $versionParts[4] !== '';
        $this->assertDirectory($root . '/releases');
        $this->assertDirectory($root . '/releases/' . $component);
        $this->componentDirectory = $root . '/releases/' . $component . '/' . $target;
        $this->assertDirectory($this->componentDirectory);
        $lockPath = $this->componentDirectory . '/.firmware.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new RuntimeException('The firmware lock path is not a regular file.');
        }
        $this->lock = @fopen($lockPath, 'c+b');
        if ($this->lock === false) {
            $this->lock = null;
            throw new RuntimeException('Unable to open the firmware lock.');
        }
        $lockStat = @fstat($this->lock);
        $lockPathStat = @lstat($lockPath);
        if ($lockStat === false || $lockPathStat === false
            || (($lockStat['mode'] & 0170000) !== 0100000)
            || $lockStat['dev'] !== $lockPathStat['dev'] || $lockStat['ino'] !== $lockPathStat['ino']) {
            $this->releaseLock();
            throw new RuntimeException('The firmware lock is not a regular file.');
        }
        if (!@chmod($lockPath, 0600)) {
            $this->releaseLock();
            throw new RuntimeException('Unable to protect the firmware lock.');
        }
        if (!flock($this->lock, LOCK_EX)) {
            $this->releaseLock();
            throw new RuntimeException('Unable to lock the firmware build directory.');
        }

        try {
            $tagExists = trim($this->runGit($root, ['tag', '--list', $this->tag]));
            if ($tagExists !== '') {
                $tagCommit = strtolower(trim($this->runGit($root, ['rev-parse', '--verify', 'refs/tags/' . $this->tag . '^{commit}'])));
                if ($tagCommit !== $commit) {
                    throw new RuntimeException('The existing Git tag points to a different commit.');
                }
            }

            $finalDirectory = $this->componentDirectory . '/v' . $version;
            $this->assertNoPathLink($finalDirectory);
            if (file_exists($finalDirectory)) {
                $this->assertPreparedFirmware($finalDirectory);
                $this->completingFirmware = true;
            }

            $stagingDirectory = $this->componentDirectory . '/.release-v' . $version . '-' . bin2hex(random_bytes(8));
            $this->assertNoPathLink($stagingDirectory);
            if (!@mkdir($stagingDirectory, 0700)) {
                throw new RuntimeException('Unable to create a private temporary release directory.');
            }
            $this->versionDirectory = $stagingDirectory;
            $this->notesPath = $this->versionDirectory . '/release-notes.md';
            if ($notesPath === null) {
                $subject = trim($this->runGit($root, ['show', '-s', '--format=%s', $commit]));
                $subject = str_replace(['`', "\r", "\n"], ["'", ' ', ' '], $subject);
                $notes = '# Tracker ' . $version . "\n\n"
                    . ($workingTree ? 'Basis-Commit des Arbeitsbaums: `' : 'Quellcode-Commit: `') . $commit . "`.\n\n"
                    . 'Commit-Betreff: ' . ($subject === '' ? '(kein Betreff)' : $subject) . "\n\n"
                    . "Paketprüfung ersetzt keine Funktions-/Hardwareabnahme.\n";
            } else {
                if (!is_file($notesPath) || is_link($notesPath)) {
                    throw new RuntimeException('The notes source is missing or is not a regular file.');
                }
                $notes = file_get_contents($notesPath);
                if ($notes === false) {
                    throw new RuntimeException('Unable to read the notes source.');
                }
            }
            if ($workingTree) {
                $notes = "Dieser Build enthält uncommittete Änderungen am H707-Quellstand.\n\n" . $notes;
            }
            $this->writeFile($this->notesPath, $notes);
        } catch (Throwable $error) {
            $this->cleanupDirectory($this->versionDirectory ?? '');
            $this->releaseLock();
            throw $error;
        }
    }

    // ZIP uses the upper 16 bits for the Unix file type and permission bits.
    public static function addZipFile(ZipArchive $zip, string $name, string $bytes, ?int $timestamp = null): void
    {
        if (!$zip->addFromString($name, $bytes)
            || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)
            || ($timestamp !== null && !$zip->setMtimeName($name, $timestamp))) {
            throw new RuntimeException('Unable to write ZIP entry: ' . $name);
        }
    }

    public function path(string $kind): string
    {
        if ($this->published) {
            throw new LogicException('The release has already been published.');
        }
        $names = [
            'tracker-gtfw' => 'tracker-v' . $this->version . '.gtfw',
            'tracker-bin' => 'tracker-v' . $this->version . '.bin',
        ];
        if (!isset($names[$kind])) {
            throw new InvalidArgumentException('Asset kind is not valid for this component.');
        }

        return $this->versionDirectory . '/' . $names[$kind];
    }

    /** @param list<string> $kinds
     *  @return array{release_directory: string, manifest: string}
     */
    public function publish(array $kinds): array
    {
        if ($this->published) {
            throw new LogicException('The release has already been published.');
        }
        try {
            return $this->publishLocked($kinds);
        } catch (Throwable $error) {
            $this->cleanupDirectory($this->versionDirectory ?? '');
            $this->releaseLock();
            throw $error;
        }
    }

    /** @param list<string> $kinds
     *  @return array{release_directory: string, manifest: string}
     */
    private function publishLocked(array $kinds): array
    {
        $allowed = ['tracker-gtfw', 'tracker-bin'];
        if ($kinds === [] || !array_is_list($kinds)) {
            throw new InvalidArgumentException('Publish requires a nonempty list of unique asset kinds.');
        }
        foreach ($kinds as $kind) {
            if (!is_string($kind) || !in_array($kind, $allowed, true)) {
                throw new InvalidArgumentException('Asset kind is not valid for this component.');
            }
        }
        if (count($kinds) !== count(array_unique($kinds))) {
            throw new InvalidArgumentException('Publish requires a nonempty list of unique asset kinds.');
        }
        $assets = [];
        $expectedFiles = ['release-notes.md' => true];
        foreach ($kinds as $kind) {
            $path = $this->path($kind);
            $name = basename($path);
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException('A requested release asset is missing or not a regular file.');
            }
            $realPath = realpath($path);
            if ($realPath === false || dirname($realPath) !== $this->versionDirectory) {
                throw new RuntimeException('A requested release asset resolves outside the staging directory.');
            }
            $size = filesize($path);
            $sha256 = hash_file('sha256', $path);
            if ($size === false || $size < 1 || $sha256 === false) {
                throw new RuntimeException('Unable to inspect a requested release asset.');
            }
            $assets[] = ['kind' => $kind, 'file' => $name, 'size' => $size, 'sha256' => $sha256];
            $expectedFiles[$name] = true;
        }

        $entries = scandir($this->versionDirectory);
        if ($entries === false) {
            throw new RuntimeException('Unable to inspect the staging directory.');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!isset($expectedFiles[$entry]) || !is_file($this->versionDirectory . '/' . $entry) || is_link($this->versionDirectory . '/' . $entry)) {
                throw new RuntimeException('The staging directory contains an unexpected file or path.');
            }
        }
        foreach (array_keys($expectedFiles) as $expected) {
            if (!is_file($this->versionDirectory . '/' . $expected) || is_link($this->versionDirectory . '/' . $expected)) {
                throw new RuntimeException('The staging directory is missing a required file.');
            }
        }

        $manifest = [
            'schema' => 1,
            'component' => $this->component,
            'version' => $this->version,
            'tag' => $this->tag,
            'commit' => $this->commit,
            'source_time_utc' => $this->sourceTime,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'prerelease' => $this->prerelease,
            'notes' => 'release-notes.md',
            'assets' => $assets,
        ];
        $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $manifestPath = $this->versionDirectory . '/release.json';
        $this->writeFile($manifestPath, $manifestBytes);

        $sumFiles = [];
        foreach ($assets as $asset) {
            $sumFiles[$asset['file']] = $asset['sha256'];
        }
        $sumFiles['release-notes.md'] = hash_file('sha256', $this->notesPath);
        $sumFiles['release.json'] = hash('sha256', $manifestBytes);
        ksort($sumFiles, SORT_STRING);
        $sums = '';
        foreach ($sumFiles as $name => $sha256) {
            if (!is_string($sha256)) {
                throw new RuntimeException('Unable to calculate a release file checksum.');
            }
            $sums .= $sha256 . '  ' . $name . "\n";
        }
        $this->writeFile($this->versionDirectory . '/SHA256SUMS', $sums);

        $finalDirectory = $this->componentDirectory . '/v' . $this->version;
        $directoryMoved = false;
        $added = [];
        try {
            $this->assertNoPathLink($finalDirectory);
            if ($this->completingFirmware) {
                $this->assertPreparedFirmware($finalDirectory);
            } elseif (file_exists($finalDirectory)) {
                throw new RuntimeException('The target release directory already exists.');
            }
            if ($this->completingFirmware) {
                $binary = 'tracker-v' . $this->version . '.bin';
                if (!isset($sumFiles[$binary]) || $sumFiles[$binary] !== $this->preparedFirmwareHash) {
                    throw new RuntimeException('Staged firmware differs from the first build step.');
                }
                $files = array_diff(array_keys($sumFiles), [$binary, 'release.json']);
                foreach ([...$files, 'SHA256SUMS', 'release.json'] as $name) {
                    $output = $finalDirectory . '/' . $name;
                    if (file_exists($output) || is_link($output) || !rename($this->versionDirectory . '/' . $name, $output)) {
                        throw new RuntimeException('Unable to publish release file: ' . $name);
                    }
                    $added[] = $output;
                }
                $this->cleanupDirectory($this->versionDirectory);
            } else {
                if (!@rename($this->versionDirectory, $finalDirectory)) {
                    throw new RuntimeException('Unable to move the completed release into its final directory.');
                }
                $directoryMoved = true;
            }
            foreach (array_keys($expectedFiles) as $name) {
                if (!@chmod($finalDirectory . '/' . $name, 0644)) {
                    throw new RuntimeException('Unable to set published release file permissions.');
                }
            }
            if (!@chmod($finalDirectory . '/release.json', 0644)
                || !@chmod($finalDirectory . '/SHA256SUMS', 0644)
                || !@chmod($finalDirectory, 0755)) {
                throw new RuntimeException('Unable to set published release directory permissions.');
            }
            $this->published = true;
            $this->releaseLock();

            return [
                'release_directory' => $finalDirectory,
                'manifest' => $finalDirectory . '/release.json',
            ];
        } catch (Throwable $error) {
            foreach ($added as $output) {
                @unlink($output);
            }
            if ($directoryMoved) {
                $this->cleanupDirectory($finalDirectory);
            }
            $this->cleanupDirectory($this->versionDirectory);
            throw $error;
        }
    }

    public function __destruct()
    {
        if (!$this->published) {
            $this->cleanupDirectory($this->versionDirectory ?? '');
        }
        $this->releaseLock();
    }

    /** @param list<string> $arguments */
    private function runGit(string $directory, array $arguments): string
    {
        $command = array_merge(['git', '-C', $directory], $arguments);
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start Git.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Unable to read Git output.');
        }
        if ($status !== 0) {
            throw new RuntimeException('Git could not resolve the requested release source.');
        }

        return $stdout;
    }

    private function assertPreparedFirmware(string $directory): void
    {
        $manifest = $directory . '/release.json';
        if (file_exists($manifest) || is_link($manifest)) {
            throw new RuntimeException('The release manifest already exists: ' . $manifest);
        }
        $name = 'tracker-v' . $this->version . '.bin';
        $binary = $directory . '/' . $name;
        if ($this->preparedFirmwareHash === null || !is_dir($directory)
            || scandir($directory) !== ['.', '..', $name] || is_link($binary) || !is_file($binary)
            || hash_file('sha256', $binary) !== $this->preparedFirmwareHash) {
            throw new RuntimeException('The target release directory already exists and is not the matching firmware build.');
        }
    }

    private function assertDirectory(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_dir($path) || realpath($path) === false) {
            throw new RuntimeException('A required release directory is missing or is a symlink.');
        }
    }

    private function assertNoPathLink(string $path): void
    {
        $parent = dirname($path);
        if (is_link($parent) || realpath($parent) !== $parent || is_link($path)) {
            throw new RuntimeException('A release path contains a symlink.');
        }
    }

    private function writeFile(string $path, string $bytes): void
    {
        if (is_link($path) || file_exists($path)) {
            throw new RuntimeException('Refusing to overwrite an existing release file.');
        }
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Unable to create a release file.');
        }
        try {
            if (!@chmod($path, 0600)) {
                @fclose($handle);
                $handle = null;
                @unlink($path);
                throw new RuntimeException('Unable to protect a release staging file.');
            }
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $written = @fwrite($handle, substr($bytes, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Unable to write a release file.');
                }
                $offset += $written;
            }
            if (!@fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
                throw new RuntimeException('Unable to synchronize a release file.');
            }
            if (!@fclose($handle)) {
                $handle = null;
                throw new RuntimeException('Unable to close a release file.');
            }
            $handle = null;
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
    }

    private function cleanupDirectory(string $directory): void
    {
        if ($directory === '' || (!file_exists($directory) && !is_link($directory))) {
            return;
        }
        if (is_link($directory) || !is_dir($directory)) {
            @unlink($directory);
            return;
        }
        $entries = @scandir($directory);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                $this->cleanupDirectory($path);
            }
        }
        @rmdir($directory);
    }

    private function releaseLock(): void
    {
        if (is_resource($this->lock)) {
            @flock($this->lock, LOCK_UN);
            @fclose($this->lock);
        }
        $this->lock = null;
    }
}
