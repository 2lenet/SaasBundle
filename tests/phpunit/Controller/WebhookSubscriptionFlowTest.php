<?php

declare(strict_types=1);

namespace Lle\SaasBundle\Tests\Controller;

use ArrayObject;
use Doctrine\ORM\EntityManagerInterface;
use Lle\SaasBundle\Entity\Customer;
use Lle\SaasBundle\Entity\Plan;
use Lle\SaasBundle\Entity\StripeEvent;
use Lle\SaasBundle\Entity\Subscription;
use Lle\SaasBundle\Enum\StripeEventStatus;
use Lle\SaasBundle\Enum\SubscriptionStatus;
use Lle\SaasBundle\Event\SubscriptionActivatedEvent;
use Lle\SaasBundle\Service\CheckoutService;
use Lle\SaasBundle\Stripe\StripeAppScope;
use Lle\SaasBundle\Tests\Entity\CustomerTest;
use Lle\SaasBundle\Tests\Fixtures\Stripe\FakeStripeHttpClient;
use Lle\SaasBundle\Tests\Fixtures\Stripe\StripeEventPayload;
use Lle\SaasBundle\Tests\Kernel\TestKernel;
use Lle\SaasBundle\Tests\Repository\DatabaseTestCase;
use Lle\SaasBundle\Webhook\StripeEventType;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A signed Stripe delivery through the whole chain: controller, processor, subscription handler, synchronizer,
 * event of the application; and the checkout confirmed on the success page before its webhook.
 */
class WebhookSubscriptionFlowTest extends WebTestCase
{
    public const EVENT_ID = 'evt_flow';
    public const PLAN_CODE = 'pro';
    public const SESSION_ID = 'cs_flow';

    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;
    protected FakeStripeHttpClient $stripe;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;
        DatabaseTestCase::resetSchema($entityManager);

        $this->stripe = new FakeStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        parent::tearDown();
    }

    public function testCreatedSubscriptionGivesAccessAndNotifiesTheApplication(): void
    {
        $this->givenCustomerAndPlan();
        $activated = $this->recordActivations();
        // the handler reads the subscription again from Stripe
        $this->stripe->queue(StripeEventPayload::subscription());

        $this->deliverSubscriptionCreated();

        $this->assertResponseIsSuccessful();
        $this->assertSame([StripeEventPayload::SUBSCRIPTION_ID], $activated->getArrayCopy());
        $this->entityManager->clear();
        $subscription = $this->entityManager->getRepository(Subscription::class)->findOneBy(['stripeSubscriptionId' => StripeEventPayload::SUBSCRIPTION_ID]);
        $this->assertNotNull($subscription);
        $this->assertSame(SubscriptionStatus::Active, $subscription->getStatus());
        $this->assertSame(self::PLAN_CODE, $subscription->getPlan()?->getCode());
        $this->assertSame(StripeEventPayload::QUANTITY, $subscription->getQuantity());
        $this->assertSame(CustomerTest::CUSTOMER_NAME, $subscription->getCustomer()?->getName());
        $journal = $this->entityManager->getRepository(StripeEvent::class)->findOneBy(['stripeEventId' => self::EVENT_ID]);
        $this->assertSame(StripeEventStatus::Processed, $journal?->getStatus());
    }

    public function testCheckoutConfirmedOnTheSuccessPageBeforeTheWebhookNotifiesTheApplicationOnce(): void
    {
        $customer = $this->givenCustomerAndPlan();
        $activated = $this->recordActivations();
        $this->stripe->queue([
            'id' => self::SESSION_ID,
            'object' => 'checkout.session',
            'mode' => CheckoutService::MODE_SUBSCRIPTION,
            'status' => 'complete',
            'client_reference_id' => (string) $customer->getId(),
            'customer' => StripeEventPayload::STRIPE_CUSTOMER_ID,
            'metadata' => [StripeAppScope::METADATA_APP => TestKernel::APP_ID],
            'subscription' => StripeEventPayload::SUBSCRIPTION_ID,
        ]);
        $this->stripe->queue(StripeEventPayload::subscription());
        /** @var CheckoutService $checkoutService */
        $checkoutService = static::getContainer()->get(CheckoutService::class);

        $confirmed = $checkoutService->confirm($customer, self::SESSION_ID);

        $this->assertSame(SubscriptionStatus::Active, $confirmed?->getStatus());
        $this->assertSame([StripeEventPayload::SUBSCRIPTION_ID], $activated->getArrayCopy());

        // the webhook arrives next: nothing left to change, no second notification
        $this->stripe->queue(StripeEventPayload::subscription());
        $this->deliverSubscriptionCreated();

        $this->assertResponseIsSuccessful();
        $this->assertSame([StripeEventPayload::SUBSCRIPTION_ID], $activated->getArrayCopy());
    }

    protected function givenCustomerAndPlan(): Customer
    {
        $customer = new Customer();
        $customer->setName(CustomerTest::CUSTOMER_NAME)->setStripeCustomerId(StripeEventPayload::STRIPE_CUSTOMER_ID);
        $plan = new Plan();
        $plan->setCode(self::PLAN_CODE)->setLabel('Pro')->setStripeProductId('prod_pro')->setStripePriceId(StripeEventPayload::STRIPE_PRICE_ID);
        $this->entityManager->persist($customer);
        $this->entityManager->persist($plan);
        $this->entityManager->flush();

        return $customer;
    }

    /**
     * @return ArrayObject<int, string|null> ids of the subscriptions activated, filled as the events are dispatched
     */
    protected function recordActivations(): ArrayObject
    {
        /** @var ArrayObject<int, string|null> $activated */
        $activated = new ArrayObject();
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(SubscriptionActivatedEvent::class, static function (SubscriptionActivatedEvent $event) use ($activated): void {
            $activated[] = $event->getSubscription()->getStripeSubscriptionId();
        });

        return $activated;
    }

    protected function deliverSubscriptionCreated(): void
    {
        $payload = StripeEventPayload::json(self::EVENT_ID, StripeEventType::CUSTOMER_SUBSCRIPTION_CREATED, StripeEventPayload::subscription());

        $this->client->request('POST', WebhookControllerTest::WEBHOOK_URL, [], [], [
            'HTTP_STRIPE_SIGNATURE' => StripeEventPayload::sign($payload, TestKernel::WEBHOOK_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }
}
