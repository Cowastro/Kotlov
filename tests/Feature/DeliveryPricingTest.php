<?php

namespace Tests\Feature;

use App\Http\Controllers\CheckoutController;
use Tests\TestCase;

class DeliveryPricingTest extends TestCase
{
    public function test_belarus_delivery_uses_tiers_below_free_threshold(): void
    {
        config()->set('shop.delivery_methods.transport', [
            'name' => 'ТК',
            'price' => 25,
            'free_from' => 1000,
            'tiers' => [['from' => 500, 'price' => 15]],
        ]);

        $this->assertSame(25.0, CheckoutController::calcDelivery('transport', 499.99));
        $this->assertSame(15.0, CheckoutController::calcDelivery('transport', 500));
        $this->assertSame(15.0, CheckoutController::calcDelivery('transport', 999.99));
        $this->assertSame(0.0, CheckoutController::calcDelivery('transport', 1000));
    }

    public function test_method_without_tiers_keeps_flat_price(): void
    {
        config()->set('shop.delivery_methods.courier', [
            'name' => 'Курьер',
            'price' => 20,
            'free_from' => 500,
        ]);

        $this->assertSame(20.0, CheckoutController::calcDelivery('courier', 499));
        $this->assertSame(0.0, CheckoutController::calcDelivery('courier', 500));
    }
}
