<?php

namespace Tests\Unit;

use App\Services\Contact\Directory;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function test_indonesian_number()
    {
        self::assertSame('+6281234567890', Directory::phone('081234567890'));
    }
}
