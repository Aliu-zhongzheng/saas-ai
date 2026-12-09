<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Health ping smoke test —— 只钉结构不硬编 code 数值。
     * ApiResponse 契约：code / data / message / request_id / timestamp。
     */
    public function testHealthPingReturnsOk(): void
    {
        $response = $this->get('/api/v1/ping');

        $response->assertOk();
        $response->assertJsonStructure(['code', 'data', 'message']);
    }
}
