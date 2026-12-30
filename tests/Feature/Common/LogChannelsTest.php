<?php

namespace Tests\Feature\Common;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\StreamHandler;
use Tests\TestCase;

class LogChannelsTest extends TestCase
{
    public function testStderrAndStdoutShouldWriteToTheirStreams()
    {
        // The Docker images log to stderr, where "docker logs" reads
        foreach (['stderr', 'stdout'] as $channel) {
            [$handler] = Log::channel($channel)->getLogger()->getHandlers();

            $this->assertInstanceOf(StreamHandler::class, $handler);
            $this->assertSame('php://' . $channel, $handler->getUrl());
        }
    }
}
