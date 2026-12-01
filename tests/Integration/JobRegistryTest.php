<?php
declare(strict_types=1);

namespace Profit360\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Profit360\Core\App;
use Profit360\Core\Jobs\Queue;

/** Kuyruğa konan ve zamanlanan her iş türünün bir işleyicisi olmalı (yoksa iş "İş türü tanımsız" ile ölür). */
final class JobRegistryTest extends TestCase
{
    public function testEveryPushedAndScheduledJobHasHandler(): void
    {
        $app = App::get();
        $handlers = Queue::handlers();
        $root = dirname(__DIR__, 2);
        $types = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/src"));
        foreach ([...iterator_to_array($it), ...array_map(fn($f) => new \SplFileInfo($f), glob("$root/bin/*.php"))] as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'php') continue;
            preg_match_all("/Queue::push\\('([a-z_.]+)'/", (string)file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $t) $types[$t] = 'push: ' . basename($f->getPathname());
        }
        foreach ($app->modules as $mod) foreach ($mod->schedule() as [, $type]) $types[$type] = 'schedule: ' . $mod::class;
        $this->assertNotEmpty($types);
        foreach ($types as $t => $where) $this->assertContains($t, $handlers, "İşleyicisi olmayan iş türü: $t ($where)");
    }
}
