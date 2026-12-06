<?php

namespace Arknox\Support\Facades;

use Arknox\Console\Scheduling\Schedule as ConsoleSchedule;

/**
 * @method static \Arknox\Console\Scheduling\CallbackEvent call(string|callable $callback, array $parameters = [])
 * @method static \Arknox\Console\Scheduling\Event command(\Symfony\Component\Console\Command\Command|string $command, array $parameters = [])
 * @method static \Arknox\Console\Scheduling\CallbackEvent job(object|string $job, \UnitEnum|string|null $queue = null, \UnitEnum|string|null $connection = null)
 * @method static \Arknox\Console\Scheduling\Event exec(string $command, array $parameters = [])
 * @method static void group(\Closure $events)
 * @method static string compileArrayInput(string|int $key, array $value)
 * @method static bool serverShouldRun(\Arknox\Console\Scheduling\Event $event, \DateTimeInterface $time)
 * @method static \Arknox\Support\Collection dueEvents(\Arknox\Contracts\Foundation\Application $app)
 * @method static \Arknox\Console\Scheduling\Event[] events()
 * @method static \Arknox\Console\Scheduling\Schedule useCache(\UnitEnum|string $store)
 * @method static void macro(string $name, object|callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool hasMacro(string $name)
 * @method static void flushMacros()
 * @method static mixed macroCall(string $method, array $parameters)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes withoutOverlapping(int $expiresAt = 1440)
 * @method static void mergeAttributes(\Arknox\Console\Scheduling\Event $event)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes user(string $user)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes environments(mixed $environments)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes evenInMaintenanceMode()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes onOneServer()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes runInBackground()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes when(\Closure|bool $callback)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes skip(\Closure|bool $callback)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes name(string $description)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes description(string $description)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes cron(string $expression)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes between(string $startTime, string $endTime)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes unlessBetween(string $startTime, string $endTime)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everySecond()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyTwoSeconds()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyFiveSeconds()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyTenSeconds()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyFifteenSeconds()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyTwentySeconds()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyThirtySeconds()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyMinute()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyTwoMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyThreeMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyFourMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyFiveMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyTenMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyFifteenMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyThirtyMinutes()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes hourly()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes hourlyAt(array|string|int|int[] $offset)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyOddHour(array|string|int $offset = 0)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyTwoHours(array|string|int $offset = 0)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyThreeHours(array|string|int $offset = 0)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everyFourHours(array|string|int $offset = 0)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes everySixHours(array|string|int $offset = 0)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes daily()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes at(string $time)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes dailyAt(string $time)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes twiceDaily(int $first = 1, int $second = 13)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes twiceDailyAt(int $first = 1, int $second = 13, int $offset = 0)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes weekdays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes weekends()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes mondays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes tuesdays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes wednesdays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes thursdays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes fridays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes saturdays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes sundays()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes weekly()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes weeklyOn(mixed $dayOfWeek, string $time = '0:0')
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes monthly()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes monthlyOn(int $dayOfMonth = 1, string $time = '0:0')
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes twiceMonthly(int $first = 1, int $second = 16, string $time = '0:0')
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes lastDayOfMonth(string $time = '0:0')
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes daysOfMonth(array|int ...$days)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes quarterly()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes quarterlyOn(int $dayOfQuarter = 1, string $time = '0:0')
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes yearly()
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes yearlyOn(int $month = 1, int|string $dayOfMonth = 1, string $time = '0:0')
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes days(mixed $days)
 * @method static \Arknox\Console\Scheduling\PendingEventAttributes timezone(\UnitEnum|\DateTimeZone|string $timezone)
 *
 * @see \Arknox\Console\Scheduling\Schedule
 */
class Schedule extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return ConsoleSchedule::class;
    }
}
