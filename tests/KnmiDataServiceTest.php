<?php
require_once __DIR__ . '/../lib/KnmiDataService.php';

/** SQLite that answers the one MySQL-only query the importer uses. */
final class MysqlShimPdo extends PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        if (preg_match("/^SHOW TABLES LIKE '(\\w+)'$/", $query, $match)) {
            $query = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '{$match[1]}'";
        }
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

function knmiLine(string $date, string $tg = '55'): string {
    // STN,YYYYMMDD,DDVEC,FHVEC,FG,... (41 columns, blanks where not measured)
    $fields = array_fill(0, 41, '    ');
    $fields[0] = '  260';
    $fields[1] = $date;
    $fields[11] = '  ' . $tg;
    return implode(',', $fields);
}

test('data service: ZIP extraction writes only the station text file', function () {
    if (!class_exists('ZipArchive')) {
        echo "     (skipped: ZipArchive not available)\n";
        return;
    }
    $root = tempDir('knmi-zip-');
    try {
        $zipFile = $root . '/download.zip';
        $zip = new ZipArchive();
        check($zip->open($zipFile, ZipArchive::CREATE) === true);
        $zip->addFromString('etmgeg_260.txt', knmiLine('20260304') . "\n");
        $zip->addFromString('shell.php', '<?php echo "pwned";');
        $zip->addFromString('sub/other.php', '<?php');
        $zip->close();

        $service = new KnmiDataService($root);
        $result = invoke($service, 'extractWithZipArchive', $zipFile, 260);

        check($result['success'], implode(' ', $result['messages']));
        check(is_file($root . '/etmgeg_260.txt'), 'station file written');
        check(!file_exists($root . '/shell.php'), 'other entries are not extracted');
        check(!file_exists($root . '/sub'), 'no directories created');
    } finally {
        removeDir($root);
    }
});

test('data service: ZIP without a text file is refused', function () {
    if (!class_exists('ZipArchive')) {
        return;
    }
    $root = tempDir('knmi-zip-');
    try {
        $zipFile = $root . '/download.zip';
        $zip = new ZipArchive();
        $zip->open($zipFile, ZipArchive::CREATE);
        $zip->addFromString('index.php', '<?php');
        $zip->close();

        $result = invoke(new KnmiDataService($root), 'extractWithZipArchive', $zipFile, 260);
        check(!$result['success']);
        check(!file_exists($root . '/index.php'));
    } finally {
        removeDir($root);
    }
});

test('data service: built-in ZIP reader agrees with ZipArchive', function () {
    if (!class_exists('ZipArchive')) {
        return;
    }
    $root = tempDir('knmi-zip-');
    try {
        $zipFile = $root . '/download.zip';
        $zip = new ZipArchive();
        $zip->open($zipFile, ZipArchive::CREATE);
        $zip->addFromString('etmgeg_260.txt', knmiLine('20260304') . "\n");
        $zip->close();

        $result = invoke(new KnmiDataService($root), 'extractWithBuiltInZipReader', $zipFile, 260);
        check($result['success'], implode(' ', $result['messages']));
        same(knmiLine('20260304') . "\n", file_get_contents($root . '/etmgeg_260.txt'));
    } finally {
        removeDir($root);
    }
});

test('data service: parse a KNMI line, blanks become NULL', function () {
    $row = invoke(new KnmiDataService(sys_get_temp_dir()), 'parseDataLine', knmiLine('20260304'), 260);
    same('260', $row['stn']);
    same('2026-03-04', $row['yyyymmdd']);
    same('55', $row['tg']);
    same(null, $row['tx'], 'blank field');
    same(null, $row['ev24'], 'last field');
    same(41, count($row));
});

test('data service: header lines and other stations are skipped', function () {
    $service = new KnmiDataService(sys_get_temp_dir());
    same(null, invoke($service, 'parseDataLine', '# STN,YYYYMMDD,DDVEC', null));
    same(null, invoke($service, 'parseDataLine', knmiLine('20260304'), 280));
    same(null, invoke($service, 'parseDataLine', str_replace('  260', '99999', knmiLine('20260304')), null));
});

test('data service: imports into a database, blanks as NULL, no duplicates', function () {
    $root = tempDir('knmi-import-');
    try {
        file_put_contents($root . '/etmgeg_260.txt', implode("\n", [
            '# header',
            knmiLine('20260303', '40'),
            knmiLine('20260304', '55'),
        ]) . "\n");

        $pdo = new MysqlShimPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $columns = (new ReflectionProperty(KnmiDataService::class, 'columns'));
        $names = $columns->getValue(new KnmiDataService($root));
        $pdo->exec('CREATE TABLE knmi (id INTEGER PRIMARY KEY, ' . implode(', ', array_map(static function ($c) {
            return "`{$c}` VARCHAR(255)";
        }, $names)) . ', UNIQUE (stn, yyyymmdd))');

        $service = new KnmiDataService($root);
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO knmi (`' . implode('`,`', $names) . '`) VALUES ('
            . implode(',', array_fill(0, count($names), '?')) . ')');

        $first = invoke($service, 'importStationDailyData', $pdo, $stmt, 260, $root . '/etmgeg_260.txt');
        same(2, $first['inserted']);
        $second = invoke($service, 'importStationDailyData', $pdo, $stmt, 260, $root . '/etmgeg_260.txt');
        same(0, $second['inserted']);

        $row = $pdo->query("SELECT tg, tx FROM knmi WHERE yyyymmdd = '2026-03-04'")->fetch();
        same('55', $row['tg']);
        same(null, $row['tx']);
    } finally {
        removeDir($root);
    }
});
