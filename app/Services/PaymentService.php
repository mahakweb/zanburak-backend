<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentItem;
use App\Models\Discount;
use App\Models\Cart;
use App\Models\Course;
use App\Models\Path;
use App\Models\Plan;
use App\Models\Wallet;
use App\Support\GatewayCommission;
use App\Support\PaymentGatewayMetadata;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class PaymentService
{
    public $discountPercentForPath = 40;
    protected $payableMap = [
        'course' => Course::class,
        'path'   => Path::class,
        'vip'    => Plan::class,
    ];

    public function __construct(
        protected PriceCalculator $priceCalculator,
        protected DiscountService $discountService
    ) {
        $this->discountPercentForPath = $this->priceCalculator->discountPercentForPath;
    }

    public function createFromCart($user, array $options = []): Payment
    {
        $coupon = $this->discountService->currentCartCoupon($user);
        if ($coupon) {
            try {
                $this->discountService->validateForCart($coupon, $user);
            } catch (\App\Exceptions\DiscountException $e) {
                $this->discountService->persistWithoutCoupon($user);
                throw $e;
            }
        }

        return DB::transaction(function () use ($user, $options, $coupon) {
            $carts = $user->carts()->with('cartable')->lockForUpdate()->get();
            if ($carts->isEmpty()) {
                throw new \RuntimeException('سبد خرید خالی است.');
            }

            if ($coupon) {
                $this->discountService->assertUsageLimits($coupon, $user, true);
            }

            $payment = Payment::create(array_merge([
                'user_id'         => $user->id,
                'driver'          => $options['driver'] ?? config('payment.default', 'zarinpal'),
                'payment_method'  => 'bank',
                'amount'          => 0,
                'discount_amount' => 0,
                'discount_code'   => null,
                'expired_at'      => $options['expired_at'] ?? now()->addMinutes(60),
                'status'          => 0,
            ], PaymentGatewayMetadata::applyToPaymentArray($options)));

            $total = 0;
            $totalBase = 0;
            $totalFee = 0;
            $totalDiscount = 0;
            $commissionPercent = GatewayCommission::resolvePercent($options);

            foreach ($carts as $cart) {
                $item = $cart->cartable;
                if (!$item) {
                    continue;
                }

                $eligibleCoupon = ($coupon && $this->discountService->isCartItemEligible($coupon, $cart, $user))
                    ? $coupon
                    : null;
                $pricing = $this->priceCalculator->forCartItem($cart, $eligibleCoupon, $user);

                $feeBreakdown = GatewayCommission::applyToAmount(
                    $pricing['final_price'],
                    GatewayCommission::percentForPayable($commissionPercent, $item, $options)
                );

                PaymentItem::create([
                    'payment_id'          => $payment->id,
                    'payable_type'        => $cart->cartable_type,
                    'payable_id'          => $cart->cartable_id,
                    'price'               => $pricing['original_price'],
                    'discount_amount'     => $pricing['total_discount'],
                    'discount_code'       => $eligibleCoupon?->code,
                    'final_price'         => $pricing['final_price'],
                    'gateway_fee_amount'  => $feeBreakdown['fee_amount'],
                    'charged_price'       => $feeBreakdown['charged_amount'],
                ]);

                $total += $feeBreakdown['charged_amount'];
                $totalBase += $pricing['final_price'];
                $totalFee += $feeBreakdown['fee_amount'];
                $totalDiscount += $pricing['total_discount'];
            }

            $payment->update([
                'amount'              => $total,
                'base_amount'         => $totalBase,
                'gateway_fee_amount'  => $totalFee,
                'gateway_fee_percent' => $commissionPercent,
                'discount_amount'     => $totalDiscount,
                'discount_code'       => $coupon?->code,
            ] + PaymentGatewayMetadata::applyToPaymentArray($options));

            return $payment;
        });
    }

    public function recalculateGatewayFees(Payment $payment, array $options): Payment
    {
        $commissionPercent = GatewayCommission::resolvePercent($options);
        $payment->loadMissing('items.payable');

        $total = 0;
        $totalBase = 0;
        $totalFee = 0;

        foreach ($payment->items as $item) {
            $baseAmount = (int) $item->final_price;
            $itemPercent = GatewayCommission::percentForPayable(
                $commissionPercent,
                $item->payable,
                $options
            );
            $feeBreakdown = GatewayCommission::applyToAmount($baseAmount, $itemPercent);

            $item->update([
                'gateway_fee_amount' => $feeBreakdown['fee_amount'],
                'charged_price'      => $feeBreakdown['charged_amount'],
            ]);

            $total += $feeBreakdown['charged_amount'];
            $totalBase += $baseAmount;
            $totalFee += $feeBreakdown['fee_amount'];
        }

        $payment->update([
            'amount'              => $total,
            'base_amount'         => $totalBase,
            'gateway_fee_amount'  => $totalFee,
            'gateway_fee_percent' => $commissionPercent,
            'driver'              => $options['driver'] ?? $payment->driver,
            'payment_method'      => $options['payment_method'] ?? $payment->payment_method,
        ] + PaymentGatewayMetadata::applyToPaymentArray($options));

        return $payment->fresh('items');
    }


    public function startPurchase(Payment $payment, PaymentAttempt $attempt, ?string $callbackUrl = null, array $options = [])
    {
        if ($payment->status && $payment->paid_at) {
            throw new \RuntimeException('این پرداخت قبلاً تکمیل شده است.');
        }
        if ($payment->isExpired()) {
            throw new \RuntimeException('این پرداخت منقضی شده است.');
        }

        $callbackUrl = $callbackUrl ?? route('api.payment.callback', $payment->uuid);

        $driver = $options['driver'] ?? $payment->driver ?? config('payment.default', 'zarinpal');

        if ($driver === 'digipay') {
            $options = $this->mergeDigipayPurchaseOptions($payment, $options);
        }

        $purchaseAmount = (int) ($payment->gateway_paid_amount ?? $payment->amount);

        $gateway = new PaymentGateway($driver);
        $result = $gateway->purchase($purchaseAmount, $callbackUrl, $options);

        // Update attempt and payment with transaction ID
        $transactionId = $result['transaction_id'] ?? $result['authority'] ?? null;
        if ($transactionId) {
            $attempt->update(['transaction_id' => $transactionId]);
            $payment->update(['tracking_number' => $transactionId, 'resnumber' => $transactionId]);
        }

        // Return object with pay() method that returns JSON response
        return new class($result['action'] ?? '') {
            protected string $paymentUrl;

            public function __construct(string $paymentUrl)
            {
                $this->paymentUrl = $paymentUrl;
            }

            public function pay()
            {
                return new class($this->paymentUrl) {
                    protected string $paymentUrl;

                    public function __construct(string $paymentUrl)
                    {
                        $this->paymentUrl = $paymentUrl;
                    }

                    public function toJson()
                    {
                        return json_encode(['action' => $this->paymentUrl]);
                    }
                };
            }
        };
    }


    public function verify(Payment $payment, array $callbackData = []): array
    {
        return DB::transaction(function () use ($payment, $callbackData) {
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($this->isAlreadyCompleted($payment)) {
                return ['status' => 'paid', 'already_verified' => true];
            }

            try {
            $verifyOptions = $this->buildDigipayVerifyOptions($payment, $callbackData);
            $gateway = new PaymentGateway($payment->driver);
            $verifyAmount = (int) ($payment->gateway_paid_amount ?? $payment->amount);
            $result = $gateway->verify($verifyAmount, $payment->tracking_number, $verifyOptions);

            $settlement = $this->extractDigipaySettlementFields($result);
            if ($payment->payment_method === 'wallet_bank') {
                unset($settlement['gateway_paid_amount']);
            }

            $payment->update([
                'status'       => true,
                'paid_at'      => now(),
                'expired_at'   => null,
                'reference_id' => $result['reference_id'] ?? $payment->reference_id,
            ] + $settlement);

            if ($payment->driver === 'digipay' && !empty($result['digipay_type'])) {
                $this->handleDigipayPostVerify($payment, $result);
            }

            // Create receipt-like object for compatibility
            $receipt = new class($result) {
                protected array $data;

                public function __construct(array $data)
                {
                    $this->data = $data;
                }

                public function getReferenceId()
                {
                    return $this->data['reference_id'] ?? null;
                }
            };

            // تشخیص نوع پرداخت و پردازش مناسب
            if ($this->isWalletPayment($payment)) {
                $this->handleSuccessfulWalletPayment($payment, $receipt);
            } else {
                if ((int) $payment->wallet_paid_amount > 0) {
                    try {
                        $this->deductWalletSplitAmount($payment->fresh());
                    } catch (\Throwable $walletException) {
                        Log::error('Wallet split deduction failed after gateway success', [
                            'payment_id' => $payment->id,
                            'error' => $walletException->getMessage(),
                        ]);
                    }
                }
                $this->handleSuccessfulPayment($payment);
            }

            return ['status' => 'paid'];
        } catch (Exception $e) {
            $payment->update(['status' => false]);

            event(new \App\Events\Payment\PaymentFailed(
                $payment->user,
                $payment->amount,
                $e->getMessage()
            ));

            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
        });
    }

    protected function isAlreadyCompleted(Payment $payment): bool
    {
        return (bool) $payment->status && $payment->paid_at !== null;
    }

    /**
     * تشخیص اینکه آیا پرداخت مربوط به کیف پول است یا نه
     */
    protected function isWalletPayment(Payment $payment): bool
    {
        // اگر description شامل "کیف پول" باشد یا items نداشته باشد
        return str_contains($payment->description ?? '', 'کیف پول') || 
               $payment->items()->count() === 0;
    }



    public function handleSuccessfulPayment(Payment $payment): void
    {
        if (! $payment->items) {
            return;
        }

        $user = $payment->user;
        
        // جمع‌آوری اطلاعات خریدها برای ارسال یک نوتیف واحد
        $courses = [];
        $plans = [];
        $paths = [];

        foreach ($payment->items as $item) {
            $payable = $item->payable;

            if (! $payable) {
                continue;
            }

            switch ($item->payable_type) {
                case Course::class:
                    if (! app(\App\Services\Course\CourseAvailabilityService::class)->isPurchasable($payable)) {
                        break;
                    }
                    // Find the corresponding payment item for this course
                    $itemFinalPrice = $item->final_price ?? $item->price ?? 0;
                    $user->courses()->syncWithoutDetaching([
                        $payable->id => [
                            'price' => $itemFinalPrice,
                            'payment_id' => $payment->id,
                        ]
                    ]);
                    $courses[] = $payable;
                    break;

                case Path::class:
                    // TODO if user later completes the purchase and a new courseis added tho this path during this time, the new course will also be opened forthe user even though they have not paid for it 
                    $courseIdsInPaymentItems = $payment->items->where('payable_type', Course::class)->pluck('payable_id')->toArray();
                    $userCourseIds = $user->courses->pluck('id')->toArray();

                    $availableCourses = $payable->courses->where('publish', true)->filter(function ($course) use ($userCourseIds, $courseIdsInPaymentItems) {
                        return $course->type !== 'free'
                            && ! in_array($course->id, $userCourseIds)
                            && ! in_array($course->id, $courseIdsInPaymentItems)
                            && app(\App\Services\Course\CourseAvailabilityService::class)->isPurchasable($course);
                    });

                    foreach ($availableCourses as $course) {
                        $user->courses()->attach($course->id, [
                            'payment_id' => $payment->id,
                            'price' => (int) round($course->price - ($course->price * $this->discountPercentForPath / 100)),
                        ]);
                        $courses[] = $course;
                    }
                    $paths[] = $payable;
                    break;

                case Plan::class:
                    $alreadyPlan = $user->plans()
                        ->where('plans.id', $payable->id)
                        ->wherePivot('payment_id', $payment->id)
                        ->exists();
                    if ($alreadyPlan) {
                        break;
                    }
                    $user->plans()->attach($payable->id, [
                        'price' => $payable->price,
                        'expired_at' => Carbon::now()->addDays($payable->period_time),
                        'purchase_type' => 'online',
                        'payment_id' => $payment->id,
                    ]);
                    $plans[] = $payable;
                    break;

                default:
                    Log::warning("نوع ناشناخته در پرداخت: {$item->payable_type}", [
                        'payment_id' => $payment->id,
                        'item_id' => $item->id,
                    ]);
            }
        }
        
        // ارسال نوتیف‌های مناسب بر اساس محتویات خرید
        $this->sendPurchaseNotifications($user, $courses, $plans, $paths, $payment);
        
        // Dispatch Mission Purchase Events
        if (count($courses) > 0) {
            foreach ($courses as $course) {
                event(new \App\Events\Mission\PurchaseEvent($user, $course, $payment, $courses));
            }
        }
    }
    
    /**
     * ارسال نوتیف‌های خرید بر اساس محتویات
     */
    private function sendPurchaseNotifications($user, $courses, $plans, $paths, $payment)
    {
        $totalItems = count($courses) + count($plans) + count($paths);
        
        if ($totalItems === 0) {
            return;
        }
        
        // ارسال اطلاع‌رسانی
        // اگر فقط دوره خریداری شده
        if (count($courses) > 0 && count($plans) === 0 && count($paths) === 0) {
            if (count($courses) === 1) {
                // یک دوره
                event(new \App\Events\Payment\CoursePurchased(
                    $user,
                    "دوره «{$courses[0]->title}» با موفقیت برای شما فعال شد.",
                    frontendUrl("course/{$courses[0]->slug}"),
                    'مشاهده دوره',
                    $courses[0]
                ));
            } else {
                // چند دوره
                $courseTitles = collect($courses)->pluck('title')->implode('، ');
                event(new \App\Events\Payment\CoursePurchased(
                    $user,
                    count($courses) . " دوره با موفقیت برای شما فعال شد: {$courseTitles}",
                    frontendUrl('panel/courses'),
                    'مشاهده دوره‌ها',
                    $courses[0] ?? null
                ));
            }
        }
        // اگر فقط پلن VIP خریداری شده
        elseif (count($plans) > 0 && count($courses) === 0 && count($paths) === 0) {
            if (count($plans) === 1) {
                event(new \App\Events\Payment\VipUpgraded(
                    $user,
                    "عضویت ویژه «{$plans[0]->title}» با موفقیت برای شما فعال شد.",
                    frontendUrl('panel/vip'),
                    'مشاهده پلن'
                ));
            } else {
                $planTitles = collect($plans)->pluck('title')->implode('، ');
                event(new \App\Events\Payment\VipUpgraded(
                    $user,
                    count($plans) . " پلن عضویت ویژه با موفقیت برای شما فعال شد: {$planTitles}",
                    frontendUrl('panel/vip'),
                    'مشاهده پلن‌ها'
                ));
            }
        }
        // اگر ترکیبی از دوره و پلن
        else {
            $items = [];
            if (count($courses) > 0) {
                $items[] = count($courses) . " دوره";
            }
            if (count($plans) > 0) {
                $items[] = count($plans) . " پلن عضویت ویژه";
            }
            if (count($paths) > 0) {
                $items[] = count($paths) . " مسیر یادگیری";
            }
            
            $itemsText = implode(' و ', $items);
            event(new \App\Events\Payment\CoursePurchased(
                $user,
                "خرید شما با موفقیت انجام شد و {$itemsText} برای شما فعال شد.",
                frontendUrl('panel/courses'),
                'مشاهده خریدها'
            ));
        }
        
        // Record discount/coupon usage(s) for this successful payment
        $codes = collect();
        if ($payment->discount_code) {
            $codes->push($payment->discount_code);
        }
        foreach ($payment->items as $item) {
            if (!empty($item->discount_code)) {
                $codes->push($item->discount_code);
            }
        }
        $codes = $codes->filter()->unique();
        foreach ($codes as $code) {
            $discount = Discount::where('code', $code)->first();
            if ($discount) {
                try {
                    $this->discountService->recordUsage($discount, $user, $payment);
                } catch (\App\Exceptions\DiscountException $e) {
                    Log::warning('Discount usage could not be recorded', [
                        'payment_id' => $payment->id,
                        'code' => $code,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

	/**
	 * ایجاد پرداخت برای افزایش موجودی کیف پول
	 */
	public function createWalletPayment($user, array $options = []): Payment
	{
		return DB::transaction(function () use ($user, $options) {
			$payment = Payment::create([
				'user_id'         => $user->id,
				'driver'          => $options['driver'] ?? config('payment.default', 'zarinpal'),
                'payment_method'  => 'bank',
				'amount'          => $options['amount'],
				'discount_amount' => 0,
				'discount_code'   => null,
				'expired_at'      => $options['expired_at'] ?? now()->addMinutes(60),
				'status'          => 0,
				'description'     => 'افزایش موجودی کیف پول',
			]);

			return $payment;
		});
	}

	/**
	 * شروع پرداخت کیف پول
	 */
	public function startWalletPurchase(Payment $payment, PaymentAttempt $attempt, ?string $callbackUrl = null, array $options = [])
	{
		if ($payment->status && $payment->paid_at) {
			throw new \RuntimeException('این پرداخت قبلاً تکمیل شده است.');
		}
		if ($payment->isExpired()) {
			throw new \RuntimeException('این پرداخت منقضی شده است.');
		}

		$callbackUrl = $callbackUrl ?? route('api.wallet-callback');
		$driver = $options['driver'] ?? $payment->driver ?? config('payment.default', 'zarinpal');

		if ($driver === 'digipay') {
			$options = $this->mergeDigipayPurchaseOptions($payment, $options);
		}

		$gateway = new PaymentGateway($driver);
		$result = $gateway->purchase((int) $payment->amount, $callbackUrl, $options);

		// Update attempt and payment with transaction ID
		$transactionId = $result['transaction_id'] ?? $result['authority'] ?? null;
		if ($transactionId) {
			$attempt->update(['transaction_id' => $transactionId]);
			$payment->update(['tracking_number' => $transactionId, 'resnumber' => $transactionId]);
		}

		// Return object with pay() method that returns JSON response
		return new class($result['action'] ?? '') {
			protected string $paymentUrl;

			public function __construct(string $paymentUrl)
			{
				$this->paymentUrl = $paymentUrl;
			}

			public function pay()
			{
				return new class($this->paymentUrl) {
					protected string $paymentUrl;

					public function __construct(string $paymentUrl)
					{
						$this->paymentUrl = $paymentUrl;
					}

					public function toJson()
					{
						return json_encode(['action' => $this->paymentUrl]);
					}
				};
			}
		};
	}

	/**
	 * تایید پرداخت کیف پول و ایجاد رکورد wallet
	 */
	public function verifyWalletPayment(Payment $payment, array $callbackData = []): array
	{
		return DB::transaction(function () use ($payment, $callbackData) {
			$payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

			if ($this->isAlreadyCompleted($payment)) {
				return ['status' => 'paid', 'already_verified' => true];
			}

		try {
			$verifyOptions = $this->buildDigipayVerifyOptions($payment, $callbackData);
			$gateway = new PaymentGateway($payment->driver);
			$result = $gateway->verify((int) $payment->amount, $payment->tracking_number, $verifyOptions);

			$payment->update([
				'status'       => true,
				'paid_at'      => now(),
				'expired_at'   => null,
				'reference_id' => $result['reference_id'] ?? $payment->reference_id,
			]);

			// Create receipt-like object for compatibility
			$receipt = new class($result) {
				protected array $data;

				public function __construct(array $data)
				{
					$this->data = $data;
				}

				public function getReferenceId()
				{
					return $this->data['reference_id'] ?? null;
				}
			};

			$this->handleSuccessfulWalletPayment($payment, $receipt);

			return ['status' => 'paid'];
		} catch (Exception $e) {
			$payment->update(['status' => false]);
			return ['status' => 'failed', 'error' => $e->getMessage()];
		}
		});
	}

	/**
	 * پردازش پرداخت موفق کیف پول
	 */
	protected function handleSuccessfulWalletPayment(Payment $payment, $receipt): void
	{
		$user = $payment->user()->lockForUpdate()->first();
		if (! $user) {
			return;
		}

		if ($user->wallets()->where('payment_id', $payment->id)->where('type', 'increase')->exists()) {
			return;
		}

		// ایجاد رکورد wallet (uuid و reference_id خودکار ایجاد می‌شود)
		$wallet = $user->wallets()->create([
			'description' => 'افزایش موجودی کیف پول',
			'amount' => $payment->amount,
			'after_balance' => $user->wallet_balance + $payment->amount,
			'type' => 'increase',
			'payment_id' => $payment->id,
			'tracking_number' => $receipt->getReferenceId(),
		]);

		// آپدیت موجودی کاربر
		$user->update([
			'wallet_balance' => $wallet->after_balance,
		]);
	}

    public function buildPurchaseOptionsFromRequest(array $data): array
    {
        $options = [];

        if (!empty($data['driver'])) {
            $options['driver'] = $data['driver'];
        }

        if (!empty($data['gateway'])) {
            $options['driver'] = $data['gateway'];
        }

        $driver = $options['driver'] ?? null;
        $hasDirectDigipayRoute = array_key_exists('digipay_preferred_gateway', $data)
            && $data['digipay_preferred_gateway'] !== null;
        $hasDigipayMode = !empty($data['digipay_mode']);
        $isUnified = filter_var($data['digipay_unified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($isUnified) {
            $options['digipay_unified'] = true;
        } elseif ($driver === 'digipay' && !$hasDirectDigipayRoute && !$hasDigipayMode) {
            // Cart/installment flow: default to UPG credit selection unless IPG/wallet is explicit.
            $options['digipay_unified'] = true;
        } elseif ($hasDirectDigipayRoute) {
            $options['digipay_preferred_gateway'] = (int) $data['digipay_preferred_gateway'];
        }

        if ($hasDigipayMode) {
            $options['digipay_mode'] = $data['digipay_mode'];
        }

        if (!empty($data['payment_method'])) {
            $options['payment_method'] = $data['payment_method'];
        }

        return $options;
    }

    public function assertCartSupportsInstallment($user): void
    {
        $carts = $user->carts()->with('cartable')->get();

        if ($carts->isEmpty()) {
            throw new \RuntimeException('سبد خرید خالی است.');
        }

        $allEligible = $carts->every(function ($cart) {
            $item = $cart->cartable;

            return $item && (bool) ($item->allows_installment ?? false);
        });

        if (!$allEligible) {
            throw new \RuntimeException('پرداخت اقساطی فقط در صورتی مجاز است که تمام اقلام سبد خرید دارای قابلیت پرداخت اقساطی باشند.');
        }
    }

    public function prepareWalletSplitPayment(Payment $payment, $user): Payment
    {
        $walletBalance = (int) $user->wallet_balance;
        $total = (int) $payment->amount;
        $walletPart = min($walletBalance, $total);
        $gatewayPart = max(0, $total - $walletPart);

        $payment->update([
            'payment_method' => 'wallet_bank',
            'wallet_paid_amount' => $walletPart,
            'gateway_paid_amount' => $gatewayPart,
        ]);

        return $payment->fresh();
    }

    protected function deductWalletSplitAmount(Payment $payment): void
    {
        $walletPart = (int) $payment->wallet_paid_amount;
        if ($walletPart <= 0) {
            return;
        }

        DB::transaction(function () use ($payment, $walletPart) {
            $user = $payment->user()->lockForUpdate()->first();
            if (!$user) {
                return;
            }

            $alreadyDeducted = $user->wallets()
                ->where('payment_id', $payment->id)
                ->where('type', 'decrease')
                ->exists();

            if ($alreadyDeducted) {
                return;
            }

            $deduct = min($walletPart, max(0, (int) $user->wallet_balance));
            if ($deduct <= 0) {
                return;
            }

            $after = (int) $user->wallet_balance - $deduct;

            $user->wallets()->create([
                'description'     => 'کسر موجودی بابت خرید ترکیبی با درگاه بانکی',
                'amount'          => $deduct,
                'after_balance'   => $after,
                'type'            => 'decrease',
                'payment_id'      => $payment->id,
                'tracking_number' => $payment->reference_id,
            ]);

            $user->update(['wallet_balance' => $after]);

            if ($deduct !== $walletPart) {
                $payment->update(['wallet_paid_amount' => $deduct]);
            }
        });
    }

    protected function extractDigipaySettlementFields(array $verifyResult): array
    {
        $details = $verifyResult['digipay_details'] ?? null;
        if (!is_array($details)) {
            return [];
        }

        $additional = $details['additionalInfo'] ?? [];
        $currency = config('payment.drivers.digipay.currency', 'T');
        $normalize = static function ($value) use ($currency) {
            $amount = (int) ($value ?? 0);

            return $currency === 'T' ? (int) round($amount / 10) : $amount;
        };

        return [
            'digipay_verify_payload' => $details,
            'digipay_credit_amount' => $normalize($additional['creditAmount'] ?? 0),
            'digipay_cash_amount' => $normalize($additional['cashAmount'] ?? ($additional['prepaymentAmount'] ?? 0)),
            'gateway_paid_amount' => $normalize($details['amount'] ?? 0) ?: null,
            'gateway_variant' => PaymentGatewayMetadata::resolveVariantFromDigipayVerify($details),
        ];
    }

    protected function mergeDigipayPurchaseOptions(Payment $payment, array $options): array
    {
        $payment->loadMissing(['user', 'items.payable']);

        $options = array_merge($options, [
            'mobile' => $payment->user->mobile ?? null,
            'provider_id' => $payment->uuid,
        ]);

        $isWalletTopup = $this->isWalletTopupPayment($payment);
        $digipayMode = $options['digipay_mode'] ?? $payment->digipay_mode ?? null;
        $variant = $payment->gateway_variant;
        $hasCartItems = $payment->items->isNotEmpty();
        $isCartPurchase = $hasCartItems && !$isWalletTopup;
        $isDirectIpg = $variant === 'digipay-ipg'
            || (int) ($options['digipay_preferred_gateway'] ?? $payment->digipay_preferred_gateway ?? -1) === 2;

        $isUnifiedInstallment = $isCartPurchase && !$isDirectIpg && (
            !empty($options['digipay_unified'])
            || $variant === 'digipay-installment'
            || in_array($digipayMode, ['credit', 'facilities'], true)
            || (
                empty($digipayMode)
                && !isset($options['digipay_preferred_gateway'])
                && $payment->digipay_preferred_gateway === null
                && !in_array($variant, ['digipay-wallet', 'digipay-ipg'], true)
            )
        );

        unset($options['digipay_unified'], $options['digipay_mode']);

        if ($isUnifiedInstallment) {
            unset($options['digipay_preferred_gateway'], $options['preferredGateway']);

            if (!$hasCartItems) {
                throw new \RuntimeException('اطلاعات سبد خرید برای پرداخت اقساطی دیجی‌پی یافت نشد.');
            }

            $options['basketDetailsDto'] = $this->buildDigipayBasketDetails($payment);

            return $options;
        }

        if (isset($options['digipay_preferred_gateway'])) {
            $options['preferredGateway'] = (int) $options['digipay_preferred_gateway'];
            unset($options['digipay_preferred_gateway']);
        } elseif ($payment->digipay_preferred_gateway !== null) {
            $options['preferredGateway'] = (int) $payment->digipay_preferred_gateway;
        }

        if ($isCartPurchase && !$isDirectIpg) {
            unset($options['preferredGateway']);
            $options['basketDetailsDto'] = $this->buildDigipayBasketDetails($payment);
        } elseif ($hasCartItems) {
            $options['basketDetailsDto'] = $this->buildDigipayBasketDetails($payment);
        } elseif ($isWalletTopup && !isset($options['preferredGateway'])) {
            $options['basketDetailsDto'] = $this->buildDigipayWalletBasketDetails($payment);
        }

        return $options;
    }

    protected function isWalletTopupPayment(Payment $payment): bool
    {
        if (str_contains($payment->description ?? '', 'کیف پول')) {
            return true;
        }

        if ($payment->relationLoaded('items')) {
            return $payment->items->isEmpty();
        }

        return $payment->items()->count() === 0;
    }

    protected function buildDigipayWalletBasketDetails(Payment $payment): array
    {
        $rawBasketId = str_replace('-', '', (string) $payment->uuid);
        $basketId = substr($rawBasketId, 0, 30);
        $brand = (string) config('payment.drivers.digipay.brand', 'زانبورک');
        $productType = (int) config('payment.drivers.digipay.productType', 1);

        return [
            'basketId' => $basketId,
            'items' => [[
                'productCode' => 'wallet-topup',
                'brand' => $brand,
                'productType' => $productType,
                'count' => 1,
            ]],
        ];
    }

    protected function buildDigipayBasketDetails(Payment $payment): array
    {
        $digipayConfig = config('payment.drivers.digipay', []);
        $brand = (string) ($digipayConfig['brand'] ?? 'زانبورک');
        $productType = (int) ($digipayConfig['productType'] ?? 1);
        $items = [];

        foreach ($payment->items as $index => $item) {
            $payable = $item->payable;
            $items[] = [
                'productCode' => (string) ($payable->id ?? ('item-' . ($index + 1))),
                'brand' => $brand,
                'productType' => $productType,
                'count' => (int) ($item->quantity ?? 1),
            ];
        }

        if ($items === []) {
            throw new \RuntimeException('سبد خرید دیجی‌پی خالی است.');
        }

        // DigiPay requires basketId to be at most 30 characters
        $rawBasketId = str_replace('-', '', (string) $payment->uuid);
        $basketId = substr($rawBasketId, 0, 30);

        return [
            'basketId' => $basketId,
            'items' => $items,
        ];
    }

    protected function buildDigipayVerifyOptions(Payment $payment, array $callbackData): array
    {
        if ($payment->driver !== 'digipay') {
            return [];
        }

        $trackingCode = $callbackData['trackingCode']
            ?? $callbackData['tracking_code']
            ?? $callbackData['trackingcode']
            ?? $callbackData['saleTrackingCode']
            ?? $payment->tracking_number
            ?? $payment->resnumber
            ?? null;

        $providerId = $callbackData['providerId']
            ?? $callbackData['provider_id']
            ?? $payment->uuid;

        // digipay_type: 11 (IPG/UPG), 13 (BNPL), 5 (Credit)
        $rawType = $callbackData['type'] ?? $callbackData['digipay_type'] ?? null;
        $ticketType = $rawType !== null ? (int) $rawType : 11;

        $result = $callbackData['result']
            ?? $callbackData['payment_result']
            ?? $callbackData['status']
            ?? null;

        $amount = $callbackData['amount'] ?? null;

        return [
            'trackingCode' => $trackingCode,
            'providerId' => $providerId,
            'type' => $ticketType,
            'result' => $result,
            'callback_amount' => $amount,
        ];
    }

    protected function handleDigipayPostVerify(Payment $payment, array $verifyResult): void
    {
        $type = (int) ($verifyResult['digipay_type'] ?? 0);

        if (!in_array($type, [5, 13], true)) {
            return;
        }

        $trackingCode = $verifyResult['reference_id'] ?? null;
        if (empty($trackingCode)) {
            return;
        }

        $products = $payment->items
            ->map(function ($item) {
                $payable = $item->payable;
                return (string) ($payable->title ?? $payable->name ?? ('دوره ' . ($payable->id ?? $item->id)));
            })
            ->filter()
            ->values()
            ->all();

        if ($products === []) {
            $products = ['دوره آموزشی زانبورک'];
        }

        try {
            $gateway = new PaymentGateway('digipay');
            $gateway->deliverDigipay($trackingCode, $type, $products, $payment->reference_id);
        } catch (Exception $e) {
            Log::warning('DigiPay deliver failed after verify', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
