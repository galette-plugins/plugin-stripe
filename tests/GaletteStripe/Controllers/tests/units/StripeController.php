<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteStripe\Controllers\tests\units;

use Analog\Analog;
use Galette\Core\AuthThrottle;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Enums\PublicPageVisibility;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteStripe\Stripe;
use GaletteStripe\StripeHistory;
use Psr\Http\Message\ResponseInterface;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;

/**
 * Stripe controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class StripeController extends GaletteRoutingTestCase
{
    protected int $seed = 20260927223512;
    protected bool $load_plugins = true;

    /**
     * Requests sent to the (fake) Stripe API
     *
     * @var array<int, array<string, mixed>>
     */
    private array $api_calls = [];

    /**
     * Paths of the (fake) Stripe API that fail
     *
     * @var array<int, string>
     */
    private array $api_down = [];

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        //payment form is open to everyone, unless a test decides otherwise
        $this->setRawPreference('pref_bool_publicpages', value: true);
        $this->setRawPreference('pref_stripe_publicpages_visibility_form', PublicPageVisibility::Everyone->value);
        $this->api_calls = [];
        //never reach Stripe: answer as the API would
        ApiRequestor::setHttpClient(
            new readonly class (
                fn(array $call) => $this->api_calls[] = $call,
                fn(string $path): bool => array_filter(
                    $this->api_down,
                    fn(string $down) => str_starts_with($path, $down)
                ) !== []
            ) implements ClientInterface {
                /**
                 * @param \Closure(array<string, mixed>): mixed $record  Records calls
                 * @param \Closure(string): bool                $is_down Is API path failing
                 */
                public function __construct(
                    private \Closure $record,
                    private \Closure $is_down
                ) {
                }

                /**
                 * @param mixed $method            HTTP method
                 * @param mixed $absUrl            URL
                 * @param mixed $headers           Headers
                 * @param mixed $params            Parameters
                 * @param mixed $hasFile           Has file
                 * @param mixed $apiMode           API mode
                 * @param mixed $maxNetworkRetries Retries
                 *
                 * @return array{0: string, 1: int, 2: array<string, string>}
                 */
                public function request(
                    mixed $method,
                    mixed $absUrl,
                    mixed $headers,
                    mixed $params,
                    mixed $hasFile,
                    mixed $apiMode = 'v1',
                    mixed $maxNetworkRetries = null
                ): array {
                    ($this->record)(['method' => $method, 'url' => $absUrl, 'params' => $params]);
                    $path = (string)parse_url($absUrl, PHP_URL_PATH);
                    if (($this->is_down)($path)) {
                        return [json_encode(['error' => ['message' => 'Service unavailable']]), 503, []];
                    }
                    $body = match (true) {
                        str_starts_with($path, '/v1/payment_methods/') => [
                            'id' => 'pm_test',
                            'object' => 'payment_method',
                            'type' => 'card',
                            'billing_details' => ['name' => 'Jane Doe']
                        ],
                        str_starts_with($path, '/v1/charges/') => [
                            'id' => 'ch_test',
                            'object' => 'charge',
                            'receipt_url' => 'https://pay.stripe.com/receipts/test'
                        ],
                        str_starts_with($path, '/v1/country_specs/') => [
                            'id' => 'FR',
                            'object' => 'country_spec',
                            'supported_payment_currencies' => ['eur', 'usd']
                        ],
                        $path === '/v1/checkout/sessions' => [
                            'id' => 'cs_test',
                            'object' => 'checkout.session',
                            'url' => 'https://checkout.stripe.com/c/pay/cs_test'
                        ],
                        $path === '/v1/checkout/sessions/cs_test' => [
                            'id' => 'cs_test',
                            'object' => 'checkout.session',
                            'payment_intent' => 'pi_test'
                        ],
                        $path === '/v1/payment_intents/pi_test' => [
                            'id' => 'pi_test',
                            'object' => 'payment_intent',
                            'amount_received' => 1250,
                            'created' => 1790000000,
                            'metadata' => ['item_id' => '5', 'item_name' => 'donation in money'],
                            'payment_method_types' => ['card'],
                            'status' => 'succeeded'
                        ],
                        default => null
                    };
                    if ($body === null) {
                        return [json_encode(['error' => ['message' => 'Unexpected ' . $path]]), 404, []];
                    }
                    return [json_encode($body), 200, []];
                }
            }
        );
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        unset($_SERVER['REMOTE_ADDR']);
        $this->login->logout();
        $this->container->get(AuthThrottle::class)->releaseAll();
        parent::tearDown();
    }

    /**
     * Set a secret, stored in core preferences
     *
     * @param string $name  Preference name
     * @param string $value Secret
     */
    private function setSecret(string $name, string $value): void
    {
        $this->assertTrue($this->preferences->setValue($name, $value, $this->login));
    }

    /**
     * Set a plugin preference
     *
     * @param string $name  Preference name
     * @param string $value Preference value
     */
    private function setStripePref(string $name, string $value): void
    {
        $update = $this->zdb->update(STRIPE_PREFIX . Stripe::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
    }

    /**
     * Log in given member
     *
     * @param array<string,mixed> $mdata Member data
     */
    private function logMember(array $mdata): void
    {
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
    }

    /**
     * Build a payment_intent.succeeded event
     *
     * @param int $id_adh  Member ID
     * @param int $id_type Contribution type ID
     * @param int $amount  Amount, in cents
     *
     * @return array<string, mixed>
     */
    private function getSucceededEvent(int $id_adh, int $id_type, int $amount): array
    {
        return [
            'id' => 'evt_test',
            'object' => 'event',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => 'pi_test',
                    'object' => 'payment_intent',
                    'amount' => $amount,
                    'payment_method' => 'pm_test',
                    'latest_charge' => 'ch_test',
                    'metadata' => [
                        'member_id' => (string)$id_adh,
                        'item_id' => (string)$id_type,
                        'item_name' => 'donation in money'
                    ]
                ]
            ]
        ];
    }

    /**
     * Post an event to the webhook, signed with given secret
     *
     * @param array<string, mixed> $event  Event
     * @param string               $secret Secret used to sign
     */
    private function postWebhook(array $event, string $secret): ResponseInterface
    {
        return $this->postRawWebhook(json_encode($event, JSON_THROW_ON_ERROR), $secret);
    }

    /**
     * Post a raw payload to the webhook
     *
     * @param string $payload Payload
     * @param string $secret  Secret used to sign
     */
    private function postRawWebhook(string $payload, string $secret): ResponseInterface
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        $sfactory = new \Slim\Psr7\Factory\StreamFactory();
        $request = $this->createRequest(
            route_name: 'stripe_webhook',
            route_args: [],
            method: 'POST',
            content_type: 'application/json'
        )
            ->withHeader('Stripe-Signature', 't=' . $timestamp . ',v1=' . $signature)
            ->withBody($sfactory->createStream($payload));
        return $this->app->handle($request);
    }

    /**
     * Count contributions of a member
     *
     * @param int $id_adh Member ID
     */
    private function countContributions(int $id_adh): int
    {
        $select = $this->zdb->select(Contribution::TABLE);
        $select->where([\Galette\Entity\Adherent::PK => $id_adh]);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Count Stripe history entries
     */
    private function countHistory(): int
    {
        return $this->zdb->execute($this->zdb->select(STRIPE_PREFIX . StripeHistory::TABLE))->count();
    }

    /**
     * Set the amount of a contribution type
     *
     * @param int   $id_type Contribution type ID
     * @param float $amount  Amount
     */
    private function setTypeAmount(int $id_type, float $amount): void
    {
        $update = $this->zdb->update(ContributionsTypes::TABLE);
        $update->set(['amount' => $amount])->where([ContributionsTypes::PK => $id_type]);
        $this->zdb->execute($update);
    }

    /**
     * Post the payment form
     *
     * @param array<string, mixed> $data Posted data
     *
     * @phpstan-impure Stripe calls are recorded
     */
    private function postCheckout(array $data): ResponseInterface
    {
        $request = $this->createRequest('stripe_formCheckout', [], 'POST')->withParsedBody($data);
        return $this->app->handle($request);
    }

    /**
     * Assert payment form has been refused with given message
     *
     * @param ResponseInterface $test_response Response
     * @param string            $message       Expected error message
     */
    private function expectCheckoutRefused(ResponseInterface $test_response, string $message): void
    {
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('stripe_form')],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['error_detected' => [$message]]);
        $this->assertSame([], $this->api_calls);
    }

    /**
     * Only payment reasons proposed to the current user can be paid
     */
    public function testCheckoutRefusesUnproposedReason(): void
    {
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        //type 1 (annual fee) is proposed, type 7 is inactive by default
        $this->setTypeAmount(1, 20);
        $this->setTypeAmount(7, 20);
        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '7', 'amount' => '1']),
            _T("You have to select an option.", "stripe")
        );
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '1']),
            _T("You have to select an option.", "stripe")
        );
        $this->expectCheckoutRefused(
            $this->postCheckout(['amount' => '20']),
            _T("You have to select an option.", "stripe")
        );

        //membership fees are not proposed to visitors
        $this->login->logout();
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '1', 'amount' => '20']),
            _T("You have to select an option.", "stripe")
        );
        $this->expectNoLogEntry();
    }

    /**
     * Count payment form submissions from given address, as many times as given
     *
     * @param string $address Client address
     * @param int    $count   Submissions to count
     */
    private function countSubmissions(string $address, int $count): void
    {
        $throttle = $this->container->get(AuthThrottle::class);
        for ($i = 0; $i < $count; ++$i) {
            $throttle->recordEvent(scope: 'stripe-payment', identifier: $address, attempts: 120, window: 3600);
        }
    }

    /**
     * Assert payment form has been refused for too many submissions
     *
     * @param ResponseInterface $test_response Response
     */
    private function expectCheckoutThrottled(ResponseInterface $test_response): void
    {
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('stripe_form')],
            $test_response->getHeader('Location')
        );
        $messages = $this->flash_data['slimFlash']['error_detected'] ?? [];
        $this->flash_data = [];
        $this->assertCount(1, $messages);
        $this->assertMatchesRegularExpression('/^Too many requests\. Please try again in \d+ seconds\.$/', $messages[0]);
        $this->assertSame([], $this->api_calls);
        $this->expectNoLogEntry();
    }

    /**
     * Visitors cannot submit payment form endlessly
     */
    public function testCheckoutThrottlesVisitors(): void
    {
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->setTypeAmount(5, 10);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';

        //one submission short of the limit: this one goes through, and is counted
        $this->countSubmissions('192.0.2.10', 119);
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "stripe")
        );

        //the next one is refused before anything is checked
        $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));

        //another address is not held
        $_SERVER['REMOTE_ADDR'] = '192.0.2.11';
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "stripe")
        );
        $this->expectNoLogEntry();
    }

    /**
     * Logged in members are not held by the address they share with visitors
     */
    public function testCheckoutDoesNotThrottleMembers(): void
    {
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->setTypeAmount(5, 10);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $this->countSubmissions('192.0.2.10', 120);
        $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));

        $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "stripe")
        );

        //a member displaying the form does not lift what is held against visitors
        $this->assertSame(200, $this->app->handle($this->createRequest('stripe_form'))->getStatusCode());
        $this->login->logout();
        $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));
    }

    /**
     * Visitors whose address cannot be determined are counted all together
     */
    public function testCheckoutThrottlesUnknownAddresses(): void
    {
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->setTypeAmount(5, 10);
        $this->logSuperAdmin();
        $this->preferences->setValue('pref_x_forwarded_for_index', 2, $this->login);
        $this->login->logout();

        try {
            //header is shorter than expected: request did not come through the proxies
            $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.20';
            $this->countSubmissions('unknown', 119);
            $this->expectCheckoutRefused(
                $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
                _T("You have to select an option.", "stripe")
            );
            $_SERVER['HTTP_X_FORWARDED_FOR'] = 'not an address';
            $this->expectCheckoutThrottled($this->postCheckout(['item_id' => '5', 'amount' => '10']));
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            $this->logSuperAdmin();
            $this->preferences->resetValue('pref_x_forwarded_for_index', $this->login);
        }
    }

    /**
     * Amount must be a number, at least the one of the payment reason
     */
    public function testCheckoutChecksAmount(): void
    {
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->setTypeAmount(5, 10);
        $member = $this->getMemberOne();
        $this->logMember($this->dataAdherentOne());

        //including numbers too high to be charged
        $amounts = ['', 'abc', '12abc', ['12'], '1000000', '184467440737095552', '1e400'];
        foreach ($amounts as $amount) {
            $this->expectCheckoutRefused(
                $this->postCheckout(['item_id' => '5', 'amount' => $amount]),
                _T("Please enter an amount.", "stripe")
            );
        }
        foreach (['9.99', '-20', '0'] as $amount) {
            $this->expectCheckoutRefused(
                $this->postCheckout(['item_id' => '5', 'amount' => $amount]),
                _T(
                    "The amount you've entered is lower than the minimum amount for the selected option. Please choose another option or change the amount.",
                    "stripe"
                )
            );
        }

        //decimal comma is accepted
        $test_response = $this->postCheckout(['item_id' => '5', 'amount' => '12,50']);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(['https://checkout.stripe.com/c/pay/cs_test'], $test_response->getHeader('Location'));
        $this->expectNoLogEntry();

        $this->assertCount(1, $this->api_calls);
        $params = $this->api_calls[0]['params'];
        $this->assertSame(1250, $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame(
            ['member_id' => $member->id, 'item_id' => 5, 'item_name' => 'donation in money'],
            $params['payment_intent_data']['metadata']
        );

        //amount is rounded to the cent, not truncated
        $test_response = $this->postCheckout(['item_id' => '5', 'amount' => '19.99']);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertCount(2, $this->api_calls);
        $this->assertSame(1999, $this->api_calls[1]['params']['line_items'][0]['price_data']['unit_amount']);

        //highest amount
        $test_response = $this->postCheckout(['item_id' => '5', 'amount' => '999999.99']);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertCount(3, $this->api_calls);
        $this->assertSame(
            Stripe::MAX_UNIT_AMOUNT,
            $this->api_calls[2]['params']['line_items'][0]['price_data']['unit_amount']
        );
    }

    /**
     * Get a plugin preference, as stored
     *
     * @param string $name Preference name
     */
    private function getStripePref(string $name): string
    {
        $select = $this->zdb->select(STRIPE_PREFIX . Stripe::TABLE);
        $select->where(['nom_pref' => $name]);
        return $this->zdb->execute($select)->current()->val_pref;
    }

    /**
     * Post preferences
     *
     * @param array<string, string> $data Posted data
     */
    private function postPreferences(array $data): void
    {
        $request = $this->createRequest('store_stripe_preferences', [], 'POST')->withParsedBody(
            $data + ['stripe_country' => 'FR', 'stripe_currency' => 'eur']
        );
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => [_T('Stripe settings have been saved.', 'stripe')]]);
    }

    /**
     * Secrets are never sent back to the browser, and kept when left empty
     */
    public function testPreferencesSecrets(): void
    {
        $this->setStripePref('stripe_pubkey', 'pk_test_public');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_secret');
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, 'whsec_secret');
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('stripe_preferences'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('pk_test_public', $body);
        $this->assertStringNotContainsString('sk_test_secret', $body);
        $this->assertStringNotContainsString('whsec_secret', $body);
        $this->assertMatchesRegularExpression('/<input\s+type="password"\s+name="stripe_privkey"/', $body);
        $this->assertMatchesRegularExpression('/<input\s+type="password"\s+name="stripe_webhook_secret"/', $body);
        $this->expectNoLogEntry();

        //empty secrets keep the stored ones
        $this->postPreferences([
            'stripe_pubkey' => 'pk_test_public',
            'stripe_privkey' => '',
            'stripe_webhook_secret' => ' '
        ]);
        $this->assertSame('sk_test_secret', $this->preferences->getPluginValue(Stripe::PREF_PRIVKEY));
        $this->assertSame('whsec_secret', $this->preferences->getPluginValue(Stripe::PREF_WEBHOOK_SECRET));

        $this->postPreferences([
            'stripe_pubkey' => 'pk_test_public',
            'stripe_privkey' => 'sk_test_new',
            'stripe_webhook_secret' => 'whsec_new'
        ]);
        $this->assertSame('sk_test_new', $this->preferences->getPluginValue(Stripe::PREF_PRIVKEY));
        $this->assertSame('whsec_new', $this->preferences->getPluginValue(Stripe::PREF_WEBHOOK_SECRET));
        $this->expectNoLogEntry();
    }

    /**
     * Staff members choose payment reasons, but keys stay for administrators
     */
    public function testPreferencesKeysPermission(): void
    {
        $this->setStripePref('stripe_pubkey', 'pk_test_public');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_secret');

        $member_one = $this->getMemberOne();
        $staff_member = $this->getStaffMember($member_one);
        try {
            $this->logMember($this->dataAdherentOne());
            $this->assertTrue($this->login->isStaff());
            $this->assertFalse($this->login->isAdmin());

            $test_response = $this->app->handle($this->createRequest('stripe_preferences'));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertStringNotContainsString('pk_test_public', (string)$test_response->getBody());

            $this->postPreferences([
                'stripe_pubkey' => 'pk_test_staff',
                'stripe_privkey' => 'sk_test_staff'
            ]);
            $this->assertSame('pk_test_public', $this->getStripePref('stripe_pubkey'));
            $this->assertSame('sk_test_secret', $this->preferences->getPluginValue(Stripe::PREF_PRIVKEY));

            //currencies are refreshed for administrators only
            $test_response = $this->app->handle(
                $this->createRequest('refresh_currencies', [], 'POST')->withParsedBody(['country' => 'FR'])
            );
            $this->expectAuthMiddlewareRefused($test_response);
        } finally {
            $this->login->logout();
            $this->resetStaffStatus($staff_member, $member_one);
        }
    }

    /**
     * Routes are read from the controller attributes
     */
    public function testRoutes(): void
    {
        foreach (
            [
                'stripe_form' => '/plugins/stripe/form',
                'stripe_formCheckout' => '/plugins/stripe/form',
                'stripe_history' => '/plugins/stripe/logs',
                'filter_stripe_history' => '/plugins/stripe/history/filter',
                'stripe_preferences' => '/plugins/stripe/preferences',
                'store_stripe_preferences' => '/plugins/stripe/preferences',
                'refresh_currencies' => '/plugins/stripe/ajax/currencies',
                'stripe_webhook' => '/plugins/stripe/webhook',
                'stripe_success' => '/plugins/stripe/success',
                'stripe_cancel' => '/plugins/stripe/cancel',
            ] as $name => $path
        ) {
            $this->assertStringEndsWith($path, $this->routeparser->urlFor($name), $name);
        }
        $this->assertStringEndsWith(
            '/plugins/stripe/logs/page/2',
            $this->routeparser->urlFor('stripe_history', ['option' => 'page', 'value' => '2'])
        );
    }

    /**
     * Payment is stored even without its details
     */
    public function testWebhookWithoutPaymentDetails(): void
    {
        $member = $this->getMemberOne();
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, 'whsec_test');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');

        $event = $this->getSucceededEvent($member->id, 5, 1250);
        $event['data']['object']['payment_method'] = null;
        $event['data']['object']['latest_charge'] = null;
        $event['data']['object']['payment_method_types'] = ['sepa_debit'];
        $test_response = $this->postWebhook($event, 'whsec_test');

        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->assertSame([], $this->api_calls);
        $this->assertSame(1, $this->countContributions($member->id));
        $history = $this->zdb->execute($this->zdb->select(STRIPE_PREFIX . StripeHistory::TABLE))->current();
        $this->assertNull($history->payer_name);
        $this->assertNull($history->receipt_url);
        $this->assertSame('sepa_debit', $history->method);

        //details cannot be retrieved
        $this->api_down = ['/v1/payment_methods/'];
        $event = $this->getSucceededEvent($member->id, 5, 1250);
        $event['data']['object']['id'] = 'pi_other';
        $test_response = $this->postWebhook($event, 'whsec_test');

        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::WARNING, 'Unable to get details of Stripe payment pi_other');
        $this->expectNoLogEntry();
        $this->assertSame(2, $this->countContributions($member->id));
    }

    /**
     * No contribution is stored when the payment cannot be added to history
     */
    public function testWebhookHistoryFailure(): void
    {
        $member = $this->getMemberOne();
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, 'whsec_test');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');

        //too long for its column
        $event = $this->getSucceededEvent($member->id, 5, 1250);
        $event['data']['object']['id'] = str_repeat('pi_', 100);
        //on PostgreSQL, an error aborts the whole test transaction
        $savepoint = $this->zdb->isPostgres();
        if ($savepoint) {
            $this->zdb->db->query('SAVEPOINT history_failure', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        }
        $test_response = $this->postWebhook($event, 'whsec_test');
        if ($savepoint) {
            $this->zdb->db->query('ROLLBACK TO SAVEPOINT history_failure', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        }

        $this->assertSame(500, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::ERROR, 'Query error');
        $this->expectLogEntry(Analog::ERROR, 'An error occurred trying to add log entry.');
        $this->expectNoLogEntry();
        $this->assertSame(0, $this->countHistory());
        $this->assertSame(0, $this->countContributions($member->id));
    }

    /**
     * Payment form follows its visibility, displayed as well as submitted
     */
    public function testFormVisibility(): void
    {
        $name = 'pref_stripe_publicpages_visibility_form';
        $this->setTypeAmount(5, 10);
        $this->setStripePref('stripe_pubkey', 'pk_test_public');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->setRawPreference(
            'pref_publicpages_visibility_generic',
            PublicPageVisibility::Everyone->value
        );

        foreach ([PublicPageVisibility::Hidden, PublicPageVisibility::StaffOnly] as $visibility) {
            $this->setRawPreference($name, $visibility->value);
            $responses = [
                $this->app->handle($this->createRequest('stripe_form')),
                $this->postCheckout(['item_id' => '5', 'amount' => '10'])
            ];
            foreach ($responses as $test_response) {
                $this->assertSame(302, $test_response->getStatusCode());
                $this->assertSame([$this->routeparser->urlFor('slash')], $test_response->getHeader('Location'));
            }
            $this->expectFlashData(['error_detected' => [_T("Unauthorized"), _T("Unauthorized")]]);
        }
        $this->assertSame([], $this->api_calls);

        //its own visibility prevails over the default one
        $this->setRawPreference(
            'pref_publicpages_visibility_generic',
            PublicPageVisibility::Hidden->value
        );
        $this->setRawPreference($name, PublicPageVisibility::Everyone->value);
        $this->assertSame(200, $this->app->handle($this->createRequest('stripe_form'))->getStatusCode());
        $this->expectCheckoutRefused(
            $this->postCheckout(['item_id' => '9999', 'amount' => '10']),
            _T("You have to select an option.", "stripe")
        );
    }

    /**
     * Get the return page of a payment
     *
     * @param array<string, mixed> $query Query parameters
     *
     * @phpstan-impure Stripe calls are recorded
     */
    private function getReturnPage(array $query): ResponseInterface
    {
        $request = $this->createRequest(
            route_name: 'stripe_success',
            route_args: [],
            method: 'GET',
            content_type: 'text/html',
            query_params: $query
        );
        return $this->app->handle($request);
    }

    /**
     * Return page only displays payments started from the current session
     */
    public function testReturnPageOnlyShowsOwnCheckouts(): void
    {
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->setTypeAmount(5, 10);

        foreach (['cs_test', ['cs_test']] as $session_id) {
            $test_response = $this->getReturnPage(['session_id' => $session_id]);
            $this->assertSame(403, $test_response->getStatusCode());
            $this->expectLogEntry(Analog::WARNING, 'has not been started from this session');
            $this->expectNoLogEntry();
        }
        //Stripe has not been called
        $this->assertSame([], $this->api_calls);

        $test_response = $this->postCheckout(['item_id' => '5', 'amount' => '12.50']);
        $this->assertSame(['https://checkout.stripe.com/c/pay/cs_test'], $test_response->getHeader('Location'));
        $this->assertSame(['cs_test'], $this->session->stripe_checkouts);

        $test_response = $this->getReturnPage(['session_id' => 'cs_test']);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->assertStringContainsString('donation in money', (string)$test_response->getBody());
        $this->assertCount(3, $this->api_calls);
    }

    /**
     * Payment form is displayed even when no currency has been configured
     */
    public function testFormWithoutCurrency(): void
    {
        $this->setTypeAmount(5, 10);
        $this->setStripePref('stripe_pubkey', 'pk_test_public');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $delete = $this->zdb->delete(STRIPE_PREFIX . Stripe::TABLE);
        $delete->where(['nom_pref' => 'stripe_currency']);
        $this->zdb->execute($delete);

        $test_response = $this->app->handle($this->createRequest('stripe_form'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="item_id" id="in5"', $body);
        $this->assertStringContainsString('€', $body);
    }

    /**
     * History lists stored payments
     */
    public function testHistory(): void
    {
        $member = $this->getMemberOne();
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, 'whsec_test');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');
        $this->assertSame(
            200,
            $this->postWebhook($this->getSucceededEvent($member->id, 5, 1250), 'whsec_test')->getStatusCode()
        );
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('stripe_history'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('pi_test', $body);
        $this->assertStringContainsString('Jane Doe', $body);
        $this->assertStringContainsString(mb_strtoupper($member->name) . ' ' . $member->surname, $body);
    }

    /**
     * Webhook refuses notifications while no secret is configured
     */
    public function testWebhookRefusedWithoutSecret(): void
    {
        $member = $this->getMemberOne();
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, '');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');

        $test_response = $this->postWebhook(
            $this->getSucceededEvent($member->id, 5, 1000),
            ''
        );

        $this->assertSame(400, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::ERROR, 'No webhook secret value was provided');
        $this->expectNoLogEntry();
        $this->assertSame(0, $this->countHistory());
        $this->assertSame(0, $this->countContributions($member->id));
        $this->assertSame([], $this->api_calls);
    }

    /**
     * Webhook stores the contribution of a notification signed with the configured secret
     */
    public function testWebhookSignedWithSecret(): void
    {
        $member = $this->getMemberOne();
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, 'whsec_test');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');

        //type 5 is the default "donation in money"
        $test_response = $this->postWebhook($this->getSucceededEvent($member->id, 5, 1250), 'whsec_test');

        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->assertSame(1, $this->countHistory());
        $this->assertSame(1, $this->countContributions($member->id));

        $history = $this->zdb->execute($this->zdb->select(STRIPE_PREFIX . StripeHistory::TABLE))->current();
        $this->assertSame(StripeHistory::STATE_PROCESSED, (int)$history->state);
        $this->assertSame('Jane Doe', $history->payer_name);
        //time is kept
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $history->history_date);
        $this->assertEquals(12.5, $history->amount);

        //Stripe sends notifications again until it gets an answer: store only once
        $test_response = $this->postWebhook($this->getSucceededEvent($member->id, 5, 1250), 'whsec_test');
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::WARNING, 'has already been processed');
        $this->expectNoLogEntry();
        $this->assertSame(2, $this->countHistory());
        $this->assertSame(1, $this->countContributions($member->id));
        $select = $this->zdb->select(STRIPE_PREFIX . StripeHistory::TABLE);
        $select->order(StripeHistory::PK . ' DESC');
        $this->assertSame(StripeHistory::STATE_ALREADYDONE, (int)$this->zdb->execute($select)->current()->state);

        //a notification signed with another secret is refused
        $test_response = $this->postWebhook($this->getSucceededEvent($member->id, 5, 1250), 'whsec_other');
        $this->assertSame(400, $test_response->getStatusCode());
        $this->expectLogEntry(
            Analog::ERROR,
            'No signatures found matching the expected signature for payload'
        );
        $this->expectNoLogEntry();
        $this->assertSame(1, $this->countContributions($member->id));
    }

    /**
     * Webhook refuses unsigned requests and invalid payloads
     */
    public function testWebhookRefusesInvalidRequests(): void
    {
        $member = $this->getMemberOne();
        $this->setSecret(Stripe::PREF_WEBHOOK_SECRET, 'whsec_test');
        $this->setSecret(Stripe::PREF_PRIVKEY, 'sk_test_fake');

        $sfactory = new \Slim\Psr7\Factory\StreamFactory();
        $request = $this->createRequest(
            route_name: 'stripe_webhook',
            route_args: [],
            method: 'POST',
            content_type: 'application/json'
        )
            ->withBody($sfactory->createStream(
                json_encode($this->getSucceededEvent($member->id, 5, 1250), JSON_THROW_ON_ERROR)
            ));
        $test_response = $this->app->handle($request);
        $this->assertSame(400, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::ERROR, 'Request to the webhook is not signed!');
        $this->expectNoLogEntry();

        //correctly signed, but not JSON
        $test_response = $this->postRawWebhook('not a json payload', 'whsec_test');
        $this->assertSame(400, $test_response->getStatusCode());
        $this->expectLogEntry(Analog::ERROR, 'Invalid webhook payload');
        $this->expectNoLogEntry();

        $this->assertSame(0, $this->countHistory());
        $this->assertSame(0, $this->countContributions($member->id));
        $this->assertSame([], $this->api_calls);
    }
}
