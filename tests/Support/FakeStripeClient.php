<?php

namespace Tests\Support;

use ReflectionProperty;
use Stripe\Service\AbstractServiceFactory;
use Stripe\Service\Checkout\CheckoutServiceFactory;
use Stripe\Service\Checkout\SessionService;
use Stripe\Service\CustomerService;
use Stripe\StripeClient;

/**
 * Test fake for Cashier's StripeClient (resolved from the container by
 * Cashier::stripe()). Overrides getService to serve pre-seeded service
 * mocks, so no network calls happen and every API payload stays inspectable.
 * Cashier's `checkout` namespace is a two-hop factory (client → factory →
 * sessions), so the factory is seeded via its services map.
 */
final class FakeStripeClient extends StripeClient
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly CustomerService $customers,
    ) {
        parent::__construct(['api_key' => 'sk_test_slotwise_fake']);
    }

    public function getService($name)
    {
        return match ($name) {
            'checkout' => $this->checkoutFactory(),
            'customers' => $this->customers,
            default => parent::getService($name),
        };
    }

    private function checkoutFactory(): CheckoutServiceFactory
    {
        $factory = new CheckoutServiceFactory($this);

        (new ReflectionProperty(AbstractServiceFactory::class, 'services'))
            ->setValue($factory, ['sessions' => $this->sessions]);

        return $factory;
    }
}
