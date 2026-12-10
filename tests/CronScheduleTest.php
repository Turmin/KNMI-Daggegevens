<?php
require_once __DIR__ . '/../lib/KnmiDataService.php';
require_once __DIR__ . '/../lib/CronScheduleService.php';

function cronService(): CronScheduleService {
    // The constructor needs MySQL; the schedule logic does not.
    return (new ReflectionClass(CronScheduleService::class))->newInstanceWithoutConstructor();
}

function cronMatches(string $schedule, string $when): bool {
    return invoke(cronService(), 'scheduleMatches', $schedule, new DateTimeImmutable($when));
}

test('cron: fixed time matches only that minute', function () {
    check(cronMatches('15 8 * * *', '2026-03-04 08:15:00'));
    check(!cronMatches('15 8 * * *', '2026-03-04 08:16:00'));
    check(!cronMatches('15 8 * * *', '2026-03-04 09:15:00'));
});

test('cron: minute and hour steps start at zero', function () {
    check(cronMatches('*/15 * * * *', '2026-03-04 10:00:00'));
    check(cronMatches('*/15 * * * *', '2026-03-04 10:45:00'));
    check(!cronMatches('*/15 * * * *', '2026-03-04 10:20:00'));
    check(cronMatches('0 */6 * * *', '2026-03-04 18:00:00'));
});

test('cron: day-of-month steps start at day 1', function () {
    check(cronMatches('0 0 */2 * *', '2026-03-01 00:00:00'), 'day 1');
    check(cronMatches('0 0 */2 * *', '2026-03-03 00:00:00'), 'day 3');
    check(!cronMatches('0 0 */2 * *', '2026-03-02 00:00:00'), 'day 2');
});

test('cron: month steps start at January', function () {
    check(cronMatches('0 0 1 */3 *', '2026-01-01 00:00:00'), 'January');
    check(cronMatches('0 0 1 */3 *', '2026-04-01 00:00:00'), 'April');
    check(!cronMatches('0 0 1 */3 *', '2026-03-01 00:00:00'), 'March');
});

test('cron: ranges, lists and weekdays', function () {
    // 2026-03-04 is a Wednesday (3).
    check(cronMatches('30 7 * * 1-5', '2026-03-04 07:30:00'));
    check(!cronMatches('30 7 * * 0,6', '2026-03-04 07:30:00'));
    check(cronMatches('0,30 7 * * *', '2026-03-04 07:30:00'));
});

test('cron: invalid schedules never match', function () {
    check(!cronMatches('61 * * * *', '2026-03-04 07:01:00'));
    check(!cronMatches('* * *', '2026-03-04 07:01:00'));
    check(!cronMatches('a * * * *', '2026-03-04 07:01:00'));
});

test('cron: a job runs once per minute', function () {
    $service = cronService();
    $now = new DateTimeImmutable('2026-03-04 08:15:30');
    $job = ['schedule' => '15 8 * * *', 'last_run_at' => null];
    check(invoke($service, 'isDue', $job, $now));
    $job['last_run_at'] = '2026-03-04 08:15:02';
    check(!invoke($service, 'isDue', $job, $now));
    $job['last_run_at'] = '2026-03-03 08:15:02';
    check(invoke($service, 'isDue', $job, $now));
});

test('cron: describeSchedule', function () {
    same('Every 15 minutes.', CronScheduleService::describeSchedule('*/15 * * * *'));
    same('Invalid cron expression.', CronScheduleService::describeSchedule('99 * * * *'));
    check(strpos(CronScheduleService::describeSchedule('@daily'), '08:15') !== false);
});
