<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\App;
use App\Core\Cache\CacheInterface;
use App\Core\Database;
use App\Core\Migrator;
use App\Repositories\SnapshotRepository;
use App\Services\AuthService;
use App\Services\GeoBuilder;
use App\Services\ImportService;
use App\Services\SnapshotService;
use App\Services\StatisticsBuilder;

final class Console
{
    private const HELP = <<<TXT
    Kenya Voter Explorer console

      migrate                                  Apply database migrations
      import FILE [--as-at=YYYY-MM-DD] [--expected-total=N] [--replace] [--accept-differences]
                                               Check and import an IEBC PDF/TXT/CSV/XLSX file
      snapshot:list                            List registration snapshots and their status
      snapshot:build DATE                      Rebuild statistics and validation for a date
      snapshot:accept DATE --note="..."        Accept documented exceptions (with a reason)
      snapshot:publish DATE [--title="..."]    Publish a snapshot that passed validation
      snapshot:withdraw DATE --reason="..."    Take a published snapshot off the public site
      snapshot:delete-draft DATE               Delete a draft that was never published (wrong date, wrong file)
      admin:create --email=E --name=N [--role=super-admin]
                                               Create an administrator (password asked, or ADMIN_PASSWORD env)
      cache:clear                              Clear the public statistics cache
      geo:build ADM1.geojson ADM2.geojson ADM3.geojson
                                               Match boundary files to IEBC codes, write public/geo/
      routes                                   List HTTP routes

    TXT;

    public function __construct(private readonly App $app)
    {
    }

    public function run(array $argv): int
    {
        $cmd = array_shift($argv) ?? 'help';
        [$args, $opts] = $this->parseArgs($argv);
        try {
            return match ($cmd) {
                'migrate' => $this->migrate(),
                'import' => $this->import($args, $opts),
                'snapshot:list' => $this->list(),
                'snapshot:build' => $this->build($args),
                'snapshot:accept' => $this->accept($args, $opts),
                'snapshot:publish' => $this->publish($args, $opts),
                'snapshot:withdraw' => $this->withdraw($args, $opts),
                'snapshot:delete-draft' => $this->deleteDraft($args),
                'admin:create' => $this->createAdmin($opts),
                'cache:clear' => $this->cacheClear(),
                'geo:build' => $this->geo($args),
                'routes' => $this->routes(),
                default => $this->help(),
            };
        } catch (\Throwable $e) {
            fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    private function help(): int
    {
        echo self::HELP;
        return 0;
    }

    private function migrate(): int
    {
        $m = new Migrator($this->app->get(Database::class), $this->app->config->rootDir . '/database/migrations');
        $done = $m->migrate(fn ($s) => print("$s\n"));
        echo $done === [] ? "Nothing to migrate.\n" : 'Applied ' . count($done) . " migration(s).\n";
        return 0;
    }

    private function import(array $args, array $opts): int
    {
        $file = $args[0] ?? throw new \InvalidArgumentException('import needs a FILE');
        if (!is_file($file)) {
            throw new \InvalidArgumentException("No such file: $file");
        }
        $svc = $this->app->get(ImportService::class);
        $batch = $svc->preview($file, basename($file), null, $opts['as-at'] ?? null,
            isset($opts['expected-total']) ? (int) $opts['expected-total'] : null, false);
        $rep = $batch['report'];
        echo "Checked {$batch['original_filename']}: {$rep['type']}, as at " . ($rep['as_at'] ?? '?') . "\n";
        foreach ($rep['tables'] as $t) {
            echo "  {$t['level']} ({$t['scope']}): " . json_encode($t['rows_by_level']) . ', grand total ' . number_format((int) $t['grand_total']) . "\n";
        }
        foreach ($rep['warnings'] as $w) {
            echo "  WARN: $w\n";
        }
        foreach ($rep['errors'] as $e) {
            echo "  ERROR: $e\n";
        }
        if (!$rep['ok']) {
            echo "Not imported.\n";
            return 1;
        }
        $batch = $svc->confirm((int) $batch['id'], null, isset($opts['replace']), isset($opts['accept-differences']));
        foreach ($batch['result_data']['results'] ?? [] as $r) {
            echo strtoupper($r['outcome']) . ': ' . $r['message'] . "\n";
        }
        if (!empty($batch['result_data']['snapshot_validation'])) {
            echo "Snapshot validation: {$batch['result_data']['snapshot_validation']} (draft until published)\n";
        }
        return in_array($batch['status'], ['imported', 'imported_with_differences', 'unchanged'], true) ? 0 : 1;
    }

    private function list(): int
    {
        foreach ($this->app->get(SnapshotRepository::class)->all() as $s) {
            printf("%s  #%-3d %-10s %-11s total %s  expected %s  %s\n", $s['as_at_date'], $s['id'], $s['status'], $s['validation_status'],
                number_format((int) $s['total_registered']), number_format((int) $s['expected_total']),
                $s['exceptions_resolved_at'] ? 'exceptions accepted' : '');
        }
        return 0;
    }

    private function snapshotId(array $args): int
    {
        $date = $args[0] ?? throw new \InvalidArgumentException('Give the snapshot date (YYYY-MM-DD).');
        $s = $this->app->get(SnapshotRepository::class)->findByDate($date) ?? throw new \InvalidArgumentException("No snapshot for $date");
        return (int) $s['id'];
    }

    private function build(array $args): int
    {
        $r = $this->app->get(SnapshotService::class)->rebuild($this->snapshotId($args), null);
        foreach ($r['report']['checks'] as $c) {
            printf("  %-5s %-28s %s\n", strtoupper($c['status']), $c['check'], $c['detail']);
        }
        foreach ($r['report']['discrepancies'] as $d) {
            echo "  EXCEPTION {$d['area_key']}: {$d['detail']}\n";
        }
        echo "Validation: {$r['validation_status']}\n";
        return $r['validation_status'] === 'failed' ? 1 : 0;
    }

    private function accept(array $args, array $opts): int
    {
        $this->app->get(SnapshotService::class)->resolveExceptions($this->snapshotId($args), null, (string) ($opts['note'] ?? ''));
        echo "Exceptions accepted.\n";
        return 0;
    }

    private function publish(array $args, array $opts): int
    {
        $this->app->get(SnapshotService::class)->publish($this->snapshotId($args), null, $opts['title'] ?? null);
        echo "Published.\n";
        return 0;
    }

    private function withdraw(array $args, array $opts): int
    {
        $this->app->get(SnapshotService::class)->withdraw($this->snapshotId($args), null, (string) ($opts['reason'] ?? 'withdrawn from console'));
        echo "Withdrawn.\n";
        return 0;
    }

    private function deleteDraft(array $args): int
    {
        $this->app->get(SnapshotService::class)->deleteDraft($this->snapshotId($args), null);
        echo "Draft deleted.\n";
        return 0;
    }

    private function createAdmin(array $opts): int
    {
        $email = $opts['email'] ?? throw new \InvalidArgumentException('--email is required');
        $name = $opts['name'] ?? throw new \InvalidArgumentException('--name is required');
        $password = getenv('ADMIN_PASSWORD') ?: null;
        if ($password === null) {
            echo 'Password (min 12 characters): ';
            if (DIRECTORY_SEPARATOR === '/') {
                system('stty -echo');
            }
            $password = trim((string) fgets(STDIN));
            if (DIRECTORY_SEPARATOR === '/') {
                system('stty echo');
            }
            echo "\n";
        }
        $id = $this->app->get(AuthService::class)->createUser($name, $email, $password, [$opts['role'] ?? 'super-admin'], null);
        echo "Administrator #$id created. Sign in at /" . $this->app->config->adminLoginPath() . "\n";
        return 0;
    }

    private function cacheClear(): int
    {
        $this->app->get(CacheInterface::class)->flush();
        echo "Cache cleared.\n";
        return 0;
    }

    private function geo(array $args): int
    {
        if (count($args) !== 3) {
            throw new \InvalidArgumentException('geo:build needs the county, constituency and ward GeoJSON files.');
        }
        $report = $this->app->get(GeoBuilder::class)->build($args[0], $args[1], $args[2], $this->app->config->rootDir . '/public/geo');
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        return 0;
    }

    private function routes(): int
    {
        $router = require $this->app->config->rootDir . '/config/routes.php';
        foreach ($router($this->app)->patterns() as $p) {
            echo "$p\n";
        }
        return 0;
    }

    /** @return array{0:list<string>,1:array<string,string|bool>} */
    private function parseArgs(array $argv): array
    {
        $args = [];
        $opts = [];
        foreach ($argv as $a) {
            if (preg_match('/^--([\w-]+)(?:=(.*))?$/s', $a, $m)) {
                $opts[$m[1]] = $m[2] ?? true;
            } else {
                $args[] = $a;
            }
        }
        return [$args, $opts];
    }
}
