<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Perf;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pushword\Api\Service\AdminView;
use Symfony\Component\HttpFoundation\Request;

#[Group('benchmark')]
final class AdminViewBenchmarkTest extends TestCase
{
    public function testResolvingButtonOwnersStaysCloseToExplicitFormReferences(): void
    {
        $request = Request::create('/admin/page');
        $view = new AdminView();
        $view->describe($request, '<form><button>Warm up</button></form>');
        $buttons = str_repeat('<button type="submit">Save</button>', 4);
        $row = '<tr><td>'.str_repeat('<span>Title</span>', 40).'</td><td><form><div>'.$buttons.'</div></form></td></tr>';
        $table = '<table>'.str_repeat($row, 300).'</table>';
        $explicit = str_replace('<button ', '<button form="action" ', $table);
        $baseline = $this->measure($view, $request, $explicit, 'explicit');
        $nested = $this->measure($view, $request, $table, 'nested');

        // Relative budgets tolerate different processors and scheduling delays.
        self::assertLessThan(3 * $baseline['cpu'], $nested['cpu']);
        self::assertLessThan(2 * $baseline['peak'], $nested['peak']);
    }

    /** @return array{cpu: int, peak: int} */
    private function measure(AdminView $view, Request $request, string $table, string $label): array
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $start = $this->cpuMicros();
        $result = $view->describe($request, $table);
        $cpu = $this->cpuMicros() - $start;
        $peak = memory_get_peak_usage() - $before;
        self::assertIsArray($result['buttons']);
        self::assertCount(1200, $result['buttons']);
        fwrite(\STDERR, sprintf("[BENCHMARK] Admin %s buttons, %.2f ms CPU, %d peak heap bytes above start\n", $label, $cpu / 1000, $peak));

        return ['cpu' => $cpu, 'peak' => $peak];
    }

    private function cpuMicros(): int
    {
        $usage = getrusage();
        self::assertIsArray($usage);
        self::assertIsInt($usage['ru_utime.tv_sec']);
        self::assertIsInt($usage['ru_utime.tv_usec']);

        return $usage['ru_utime.tv_sec'] * 1_000_000 + $usage['ru_utime.tv_usec'];
    }
}
