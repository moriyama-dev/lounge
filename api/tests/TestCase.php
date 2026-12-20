<?php

namespace Tests;

use App\Models\Attachment;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // テストは本物の保存場所（添付ファイル）に触らない。DemoSeeder の片付けも偽の場所で走る。
        Storage::fake(Attachment::DISK);
    }
}
