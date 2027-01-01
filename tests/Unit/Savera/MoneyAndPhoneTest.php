<?php

namespace Tests\Unit\Savera;

use App\Services\Money;
use App\Services\PhoneNormalizer;
use PHPUnit\Framework\TestCase;

class MoneyAndPhoneTest extends TestCase
{
    public function test_money_half_up_rounding(): void
    {
        $this->assertSame('1.01', Money::normalize('1.005'));
        $this->assertSame('1.00', Money::normalize('1.004'));
        $this->assertSame('300.00', Money::mul('200.00', '1.5'));
        $this->assertSame('20.00', Money::percentOf('200.00', '10'));
        $this->assertSame('100.00', Money::half('200.00'));
        $this->assertSame('0.00', Money::clampDiscount('-5.00', '100.00'));
        $this->assertSame('100.00', Money::clampDiscount('150.00', '100.00'));
    }

    public function test_phone_e164_forms_collapse(): void
    {
        $this->assertSame('+201550000000', PhoneNormalizer::toE164('01550000000', '20'));
        $this->assertSame('+201550000000', PhoneNormalizer::toE164('00201550000000', '20'));
        $this->assertSame('+201550000000', PhoneNormalizer::toE164('+20 155-000-0000', '20'));
        // Arabic-Indic digits fold to ASCII, never stripped.
        $this->assertSame('+201550000000', PhoneNormalizer::toE164('٠١٥٥٠٠٠٠٠٠٠', '20'));
    }
}
