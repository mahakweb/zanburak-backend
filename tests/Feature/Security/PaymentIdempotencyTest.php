<?php

namespace Tests\Feature\Security;

use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class PaymentIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_credit_is_not_applied_twice_for_the_same_payment(): void
    {
        $user = User::factory()->create(['wallet_balance' => 0]);
        $payment = Payment::create([
            'user_id' => $user->id,
            'payment_method' => 'bank',
            'amount' => 50000,
            'status' => true,
            'paid_at' => now(),
            'description' => 'افزایش موجودی کیف پول',
        ]);

        $service = app(PaymentService::class);
        $receipt = new class {
            public function getReferenceId()
            {
                return 'REF-TEST';
            }
        };

        $method = new ReflectionMethod(PaymentService::class, 'handleSuccessfulWalletPayment');
        $method->setAccessible(true);
        $method->invoke($service, $payment, $receipt);
        $method->invoke($service, $payment, $receipt);

        $this->assertSame(1, $user->wallets()->where('type', 'increase')->count());
        $this->assertSame(50000, (int) $user->fresh()->wallet_balance);
    }

    public function test_already_completed_payments_are_not_reverified(): void
    {
        $user = User::factory()->create();
        $payment = Payment::create([
            'user_id' => $user->id,
            'payment_method' => 'bank',
            'amount' => 10000,
            'status' => true,
            'paid_at' => now(),
            'description' => 'افزایش موجودی کیف پول',
        ]);

        $result = app(PaymentService::class)->verify($payment, []);

        $this->assertSame('paid', $result['status']);
        $this->assertTrue($result['already_verified'] ?? false);
        $this->assertSame(0, $user->wallets()->count());
    }
}
