<?php

namespace Illuminate\Tests\Queue;

use Illuminate\Container\Container;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Once;
use PHPUnit\Framework\TestCase;
use WeakReference;

class QueueJobPayloadTest extends TestCase
{
    public function testPayloadUsesTheOnceLifecycleWithoutRetainingJobs()
    {
        Once::enable();
        Once::flush();

        try {
            $job = new class(new Container, '{"value":1}', 'sync', 'default') extends SyncJob
            {
                public int $reads = 0;

                public function getRawBody()
                {
                    $this->reads++;

                    return parent::getRawBody();
                }

                public function replacePayload(string $payload): void
                {
                    $this->payload = $payload;
                }
            };

            $this->assertSame(['value' => 1], $job->payload());
            $this->assertSame(['value' => 1], $job->payload());
            $this->assertSame(1, $job->reads);

            $job->replacePayload('{"value":2}');
            $this->assertSame(['value' => 1], $job->payload());

            $clone = clone $job;
            $this->assertSame(['value' => 2], $clone->payload());

            Once::disable();
            $this->assertSame(['value' => 2], $job->payload());

            Once::enable();
            $this->assertSame(['value' => 1], $job->payload());

            Once::flush();
            $this->assertSame(['value' => 2], $job->payload());

            $reference = WeakReference::create($job);
            unset($job, $clone);
            gc_collect_cycles();

            $this->assertNull($reference->get());
        } finally {
            Once::enable();
            Once::flush();
        }
    }
}
