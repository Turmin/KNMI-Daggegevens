<?php
require_once __DIR__ . '/../models/WeatherData.php';
require_once __DIR__ . '/../models/WeatherClimateStats.php';

function weatherData(): WeatherData {
    return new WeatherData(null);
}

function knmiRow(array $overrides = []): array {
    $columns = ['stn', 'date', 'date_formatted', 'day_name', 'month_name', 'month', 'year',
        'temp_avg', 'temp_min', 'temp_max', 'temp_ground_min', 'temp_min_hour', 'temp_max_hour',
        'temp_ground_min_period', 'wind_direction', 'wind_speed_vector', 'wind_speed_avg',
        'wind_speed_max', 'wind_speed_min', 'wind_gust_max', 'wind_speed_max_hour',
        'wind_speed_min_hour', 'wind_gust_max_hour', 'rain_amount', 'rain_duration',
        'rain_amount_max', 'rain_amount_max_hour', 'sun_duration', 'sun_percentage',
        'radiation_global', 'pressure_avg', 'pressure_max', 'pressure_min', 'pressure_max_hour',
        'pressure_min_hour', 'visibility_min', 'visibility_max', 'visibility_min_hour',
        'visibility_max_hour', 'humidity_avg', 'humidity_max', 'humidity_min',
        'humidity_max_hour', 'humidity_min_hour', 'cloud_cover', 'evaporation'];
    $row = array_fill_keys($columns, '10');
    $row['date'] = '2026-03-04';
    return array_merge($row, $overrides);
}

test('weather data: blank values become null', function () {
    same(['a' => null, 'b' => null, 'c' => '0', 'd' => 5],
        WeatherData::blankToNull(['a' => '', 'b' => '  ', 'c' => '0', 'd' => 5]));
});

test('weather data: a day with blank fields formats without errors', function () {
    // Old KNMI rows leave many fields empty; '' * 0.1 is a TypeError in PHP 8.
    $row = WeatherData::blankToNull(knmiRow([
        'temp_avg' => '', 'wind_direction' => '', 'rain_amount' => '', 'evaporation' => '',
        'visibility_min' => '', 'pressure_avg' => ''
    ]));
    $data = invoke(weatherData(), 'formatWeatherData', $row);
    same(null, $data['temperature']['avg']);
    same(null, $data['wind']['direction_text']);
    same(null, $data['precipitation']['amount']);
    same(null, $data['evaporation']);
    same(1.0, $data['temperature']['max']);
});

test('weather data: unit conversions', function () {
    $data = invoke(weatherData(), 'formatWeatherData', knmiRow([
        'temp_max' => '-35', 'wind_speed_avg' => '50', 'rain_amount' => '-1', 'wind_direction' => '225'
    ]));
    same(-3.5, $data['temperature']['max']);
    same(18.0, $data['wind']['speed_avg']);
    same(0.1, $data['precipitation']['amount'], 'trace precipitation');
    same('ZW', $data['wind']['direction_text']);
    same(3, $data['wind']['beaufort']['scale']);
});

test('weather data: wind direction text', function () {
    $wd = weatherData();
    same(null, invoke($wd, 'getWindDirectionText', null), 'missing is not calm');
    same('Windstil', invoke($wd, 'getWindDirectionText', '0'));
    same('Veranderlijk', invoke($wd, 'getWindDirectionText', '990'));
    same('N', invoke($wd, 'getWindDirectionText', '360'));
    same('N', invoke($wd, 'getWindDirectionText', '10'));
    same('O', invoke($wd, 'getWindDirectionText', '90'));
});

test('weather data: chart rows with blanks', function () {
    $row = WeatherData::blankToNull([
        'date' => '2026-03-04', 'date_short' => '4 mrt', 'temp_avg' => '', 'temp_min' => '12',
        'temp_max' => '', 'wind_speed_avg' => '', 'rain_amount' => '', 'rain_duration' => '',
        'sun_duration' => '', 'radiation_global' => '', 'pressure_avg' => ''
    ]);
    $chart = invoke(weatherData(), 'formatChartData', $row);
    same(null, $chart['temp_avg']);
    same(1.2, $chart['temp_min']);
});

function knmiTestDatabase(array $rows): PDO {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // Same shape as production: every measurement is a VARCHAR column.
    $pdo->exec('CREATE TABLE knmi (stn VARCHAR(255), yyyymmdd DATE, tg VARCHAR(255), tn VARCHAR(255),
        tx VARCHAR(255), rh VARCHAR(255), sq VARCHAR(255), fg VARCHAR(255), pg VARCHAR(255))');
    $insert = $pdo->prepare('INSERT INTO knmi VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($rows as $row) {
        $insert->execute($row);
    }
    return $pdo;
}

test('weather data: monthly stats compare numbers, not text', function () {
    $pdo = knmiTestDatabase([
        // stn, date, tg, tn, tx, rh, sq, fg, pg
        ['260', '2026-03-01', '80', '-25', '95', '12', '30', '40', '10150'],
        ['260', '2026-03-02', '110', '-5', '120', '0', '50', '60', '10100'],
        ['260', '2026-03-03', '', '', '', '', '', '', ''],
        ['260', '2026-04-01', '300', '200', '350', '0', '0', '0', '10000'],
        ['280', '2026-03-01', '999', '-999', '999', '0', '0', '0', '0'],
    ]);
    $stats = (new WeatherData($pdo))->getMonthlyStats(2026, 3, 260);
    same(3, (int)$stats['total_days']);
    same(12.0, $stats['temperature']['max'], 'max 12.0 and not 9.5 (text order)');
    same(-2.5, $stats['temperature']['min'], 'min -2.5 and not -0.5 (text order)');
    same(9.5, $stats['temperature']['avg'], 'blank day is not counted as 0');
    same(1.2, $stats['precipitation']['total']);
    same(1, (int)$stats['precipitation']['days']);
    same(0, (int)$stats['special_days']['summer_days']);
    same(2, (int)$stats['special_days']['frost_days']);
});

test('climate stats: blank columns are selected as NULL', function () {
    $source = file_get_contents(__DIR__ . '/../models/WeatherClimateStats.php');
    foreach (['tx', 'rh', 'sq'] as $column) {
        check(strpos($source, "NULLIF(TRIM({$column}), '')") !== false, $column);
    }
});
