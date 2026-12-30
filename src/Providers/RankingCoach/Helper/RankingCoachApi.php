<?php

namespace Upmind\ProvisionProviders\Seo\Providers\RankingCoach\Helper;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Upmind\ProvisionProviders\Seo\Providers\RankingCoach\Data\AccountIdentifier;
use Upmind\ProvisionProviders\Seo\Providers\RankingCoach\Data\Configuration;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;

/**
 * Ranking Coach models one user as holding many subscriptions: a base subscription
 * (e.g. Ranking Coach 360) plus optional related packages such as an ads budget.
 *
 * A package sold as an addon must therefore be activated against the user who already
 * holds the customer's base subscription; activating it against a new user is rejected
 * with "Ads package model cannot be added to a user without an active Ad subscription".
 * Upmind provisions each service independently and knows nothing of that relationship,
 * so the provider identifies the addon by its package (only ads packages return an
 * `ads_budget`) and finds the user by the customer's email address.
 *
 * @link https://www.rankingcoach.com/api/ (see AccountIdentifier for how a service
 *       addresses its own subscription afterwards)
 */
class RankingCoachApi
{
    protected Client $client;

    protected Configuration $configuration;

    public function __construct(Client $client, Configuration $configuration)
    {
        $this->client = $client;
        $this->configuration = $configuration;
    }

    /**
     * Status of whatever the service owns: the subscription for an addon,
     * otherwise the user as a whole.
     *
     * @throws GuzzleException
     */
    public function getStatus(string $username): string
    {
        $identifier = AccountIdentifier::parse($username);
        $account = $this->getAccountData($identifier->userId);

        if (!$identifier->isAddon()) {
            return $account['customer_status'];
        }

        return $this->findSubscription($account, $identifier->subscriptionId)['status'];
    }


    /**
     * @param string $userId External ID, falling back to an email address
     *
     * @return array
     * @throws GuzzleException
     */
    public function getAccountData(string $userId): array
    {
        try {
            return $this->getUser(['external_id' => $userId]);
        } catch (Exception $ex) {
            return $this->getUser(['email' => $userId]);
        }
    }

    /**
     * @param array<string, string> $identity Either an external_id or an email
     *
     * @throws GuzzleException
     */
    private function getUser(array $identity): array
    {
        return $this->makeRequest('get_user', $identity)['additional_infos'];
    }

    /**
     * @param string|null $serviceId ID of the service being provisioned. Falls back to
     *                               the customer ID, but is required for an addon
     *
     * @throws GuzzleException
     */
    public function createAccount(
        ?string $serviceId,
        string $customerId,
        string $customerEmail,
        string $customerName,
        string $domain,
        string $planId
    ): AccountIdentifier {
        $package = $this->findPackage($planId);

        // Only ads packages carry a budget, and they are sold as an addition to a
        // subscription the customer already holds rather than as a user of their own.
        if (($package['ads_budget'] ?? null) !== null) {
            return $this->createAddon($serviceId, $customerEmail, $domain, (int) $package['id']);
        }

        $externalId = (string) ($serviceId ?: $customerId);

        [$firstName, $lastName] = self::splitCustomerName($customerName);

        // First create the user
        $this->makeRequest('update_user', [
            'email' => $customerEmail,
            'firstname' => $firstName,
            'lastname' => $lastName,
            'external_id' => $externalId,
            'api_params_domain' => $domain
        ]);

        // Then activate with the requested plan/subscription.
        $this->activateUser($externalId, (int) $package['id']);

        return new AccountIdentifier($externalId);
    }

    /**
     * Add a package to the user who already holds the customer's base subscription,
     * bound to the project that service created. Tagging the subscription with this
     * service's own ID is what makes it addressable on its own afterwards.
     *
     * @throws GuzzleException
     */
    private function createAddon(
        ?string $serviceId,
        string $customerEmail,
        string $domain,
        int $subscriptionId
    ): AccountIdentifier {
        if (empty($serviceId)) {
            throw ProvisionFunctionError::create('A service ID is required to add an addon package');
        }

        $account = $this->findBaseAccount($customerEmail);
        $identifier = new AccountIdentifier((string) $account['external_id'], $serviceId);

        // A create that timed out may have landed anyway, and activating a second
        // time would leave the customer paying for two of the same subscription.
        // A cancelled one does not count: the service may be being re-provisioned.
        $existing = $this->subscriptionsFor($account, $serviceId)[0] ?? null;

        if (($existing['status'] ?? null) === 'active') {
            return $identifier;
        }

        $this->activateUser(
            $identifier->userId,
            $subscriptionId,
            $serviceId,
            $this->findProjectId($account, $domain)
        );

        return $identifier;
    }

    /**
     * The user holding the customer's existing subscription, which an addon attaches to.
     *
     * @throws GuzzleException
     */
    private function findBaseAccount(string $customerEmail): array
    {
        try {
            $account = $this->getUser(['email' => $customerEmail]);
        } catch (ProvisionFunctionError $e) {
            throw ProvisionFunctionError::create('No existing account found to add this addon package to', $e)
                ->withData(['customer_email' => $customerEmail]);
        }

        if (($account['customer_status'] ?? null) !== 'active') {
            throw ProvisionFunctionError::create('An addon package requires an active subscription on this account')
                ->withData(['customer_status' => $account['customer_status'] ?? null]);
        }

        return $account;
    }

    /**
     * Collapse all whitespace (including non-breaking spaces) and split a full name
     * into the firstname/lastname pair the provider API requires.
     *
     * RankingCoach rejects names with leading/trailing whitespace, so the raw value
     * must never be passed through unnormalised.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitCustomerName(string $customerName): array
    {
        $normalised = trim((string) preg_replace('/[\\s\\x{00A0}]+/u', ' ', $customerName));

        if ($normalised === '') {
            throw ProvisionFunctionError::create('Customer name is required!');
        }

        $parts = array_pad(explode(' ', $normalised, 2), 2, '');

        $firstName = $parts[0];
        $lastName = $parts[1] === '' ? $firstName : $parts[1];

        return [$firstName, $lastName];
    }

    /**
     * @throws GuzzleException
     */
    public function suspend(string $username): void
    {
        $this->makeRequest('deactivate_user', $this->accountBody($username));
    }

    /**
     * @throws GuzzleException
     */
    public function unsuspend(string $username): void
    {
        $identifier = AccountIdentifier::parse($username);

        if (!$identifier->isAddon()) {
            $this->activateUser($identifier->userId, null);

            return;
        }

        // Without the plan the subscription was sold on, Ranking Coach would fall
        // back to the configured default and resume the wrong product.
        $subscription = $this->findSubscription(
            $this->getAccountData($identifier->userId),
            $identifier->subscriptionId
        );

        $this->activateUser(
            $identifier->userId,
            (int) $subscription['id'],
            $identifier->subscriptionId
        );
    }

    /**
     * Move the service's own subscription onto a different plan.
     *
     * @param string $username Service identifier as returned by create()
     * @param string $planId   Package ID or name to move to
     *
     * @throws GuzzleException
     */
    public function changePackage(string $username, string $planId): void
    {
        $identifier = AccountIdentifier::parse($username);

        $package = $this->findPackage($planId);

        $account = $this->getAccountData($identifier->userId);

        if ($identifier->isAddon()) {
            $this->changeAddonPackage($identifier, $account, $package);

            return;
        }

        $userId = $identifier->userId;

        $subscriptionId = (int) $package['id'];

        $currentSubscription = $this->findBaseSubscription($account);

        // If no subscription set, activate account with provided plan
        if ($currentSubscription === null) {
            $this->activateUser($userId, $subscriptionId);

            return;
        }

        // Otherwise, if latest available subscription is not active, unsuspend (activate) first.
        if ($currentSubscription['status'] !== 'active') {
            $this->unsuspend($userId);
        }

        $body = [
            'external_id' => $userId,
            'subscription_id' => $currentSubscription['id'],
            'update_subscription_id' => $subscriptionId,
        ];

        $this->makeRequest('subscription_update', $body);
    }

    /**
     * Move an addon service between tiers, e.g. a 100 ads budget to a 250 one.
     *
     * Identifying the subscription by its external ID updates that subscription
     * alone; identifying it by plan and project, as the base path does, could match
     * the wrong one on a user holding several. The replacement inherits the external
     * ID, because new_subscription_external_id is omitted, so the service stays
     * addressable under the same username afterwards.
     *
     * @throws GuzzleException
     */
    private function changeAddonPackage(AccountIdentifier $identifier, array $account, array $package): void
    {
        if (($package['ads_budget'] ?? null) === null) {
            throw ProvisionFunctionError::create('An addon service can only be moved to another addon package')
                ->withData(['package' => $package['name'] ?? null]);
        }

        $subscription = $this->findSubscription($account, $identifier->subscriptionId);

        $this->makeRequest('subscription_update', [
            'external_id' => $identifier->userId,
            'subscription_external_id' => $identifier->subscriptionId,
            'subscription_id' => (int) $subscription['id'],
            'update_subscription_id' => (int) $package['id'],
        ]);
    }

    /**
     * @param string $username
     * @return string Login URL
     * @throws GuzzleException
     */
    public function login(string $username): string
    {
        $userId = AccountIdentifier::parse($username)->userId;

        $session = $this->getAccountData($userId)['session_id'];

        return "https://www.rankingcoach.com/index/login?session_id=$session&site_id=";
    }

    /**
     * @throws GuzzleException
     */
    public function terminate(string $username): void
    {
        //DEPRECATED $this->makeRequest('delete_user', $body);
        $this->makeRequest('deactivate_user', $this->accountBody($username));
    }

    /**
     * @param int|null    $subscriptionId         Plan to activate; null applies the configured default
     * @param string|null $subscriptionExternalId Tags the subscription so it can be addressed on its own
     * @param int|null    $projectId              Binds the subscription to an existing project
     *
     * @throws GuzzleException
     */
    public function activateUser(
        string $userId,
        ?int $subscriptionId,
        ?string $subscriptionExternalId = null,
        ?int $projectId = null
    ): void {
        $body = array_filter([
            'external_id' => $userId,
            'subscription_id' => $subscriptionId,
            'subscription_external_id' => $subscriptionExternalId,
            'project_id' => $projectId,
        ], function ($value): bool {
            return $value !== null;
        });

        $this->makeRequest('activate_user', $body);
    }

    /**
     * Request body identifying the user, narrowed to a single subscription for an
     * addon so that the sibling subscriptions on that user are left alone.
     *
     * Verified against the test API: deactivate_user with a subscription_external_id
     * cancels only that subscription and leaves both the base subscription and the
     * user active. Without one it cancels every subscription the user has, so
     * suspending or terminating a base service also stops any addon attached to it.
     */
    private function accountBody(string $username): array
    {
        $identifier = AccountIdentifier::parse($username);

        $body = ['external_id' => $identifier->userId];

        if ($identifier->isAddon()) {
            $body['subscription_external_id'] = $identifier->subscriptionId;
        }

        return $body;
    }

    /**
     * The active project matching the given domain, which an addon subscription binds to.
     *
     * @throws GuzzleException
     */
    private function findProjectId(array $account, string $domain): int
    {
        $projects = (array) ($account['projects'] ?? []);

        $matches = array_filter($projects, function (array $project) use ($domain): bool {
            return ($project['status'] ?? null) === 'active'
                && self::normaliseDomain((string) ($project['domain'] ?? '')) === self::normaliseDomain($domain);
        });

        if (count($matches) !== 1) {
            throw ProvisionFunctionError::create(
                sprintf('Expected 1 active project for %s, found %s', $domain, count($matches))
            )->withData(['user_id' => $account['external_id'] ?? null, 'projects' => $projects]);
        }

        return (int) array_values($matches)[0]['id'];
    }

    /**
     * The subscription the user's own service is sold on.
     *
     * Addon subscriptions are excluded, because they belong to another service and
     * replacing one would destroy it. Only an addon carries an external ID, which
     * Ranking Coach returns as an empty string (not null) when there is none.
     *
     * @return array|null Null when the user has no subscription of their own
     */
    private function findBaseSubscription(array $account): ?array
    {
        return $this->subscriptionsFor($account, '')[0] ?? null;
    }

    /**
     * The subscription an addon service currently owns.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function findSubscription(array $account, string $subscriptionExternalId): array
    {
        $matches = $this->subscriptionsFor($account, $subscriptionExternalId);

        if ($matches === []) {
            throw ProvisionFunctionError::create('Subscription ' . $subscriptionExternalId . ' not found')
                ->withData(['subscriptions' => $account['subscriptions'] ?? null]);
        }

        return $matches[0];
    }

    /**
     * Subscriptions carrying the given external ID, the current one first: active
     * before inactive, then newest before oldest.
     *
     * More than one can match. A tier change leaves the superseded subscription in
     * place as cancelled, under the same external ID as its replacement, so picking
     * the first in the API's order would eventually return a dead subscription.
     *
     * @return array<int, array> Empty when nothing matches
     */
    private function subscriptionsFor(array $account, string $subscriptionExternalId): array
    {
        $matches = array_values(array_filter(
            (array) ($account['subscriptions'] ?? []),
            function (array $subscription) use ($subscriptionExternalId): bool {
                return (string) ($subscription['subscription_external_id'] ?? '') === $subscriptionExternalId;
            }
        ));

        // "created" is a Y-m-d H:i:s string, which sorts chronologically as it stands.
        usort($matches, function (array $a, array $b): int {
            return [$b['status'] === 'active', $b['created']] <=> [$a['status'] === 'active', $a['created']];
        });

        return $matches;
    }

    private static function normaliseDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = (string) preg_replace('#^https?://#', '', $domain);
        $domain = (string) preg_replace('#^www\.#', '', $domain);

        return rtrim($domain, '/');
    }

    /**
     * The package matching the provided ID/Name, otherwise error.
     *
     * @throws GuzzleException
     */
    private function findPackage(string $package): array
    {
        $response = $this->makeRequest('get_subscriptions');

        foreach ($response as $subscription) {
            if ($this->isMatchingSubscription($package, $subscription)) {
                return $subscription;
            }
        }

        throw ProvisionFunctionError::create('Subscription ' . $package . ' not found')
            ->withData(['response' => $response]);
    }

    private function isMatchingSubscription(string $package, array $subscription): bool
    {
        if (!isset($subscription['id'], $subscription['name'])) {
            return false;
        }

        if (!is_numeric($package)) {
            return $package === (string) $subscription['name'];
        }

        return $package === (string) $subscription['id'];
    }

    /**
     * @throws GuzzleException
     */
    private function makeRequest(string $endpoint, ?array $body = null): ?array
    {
        if ($body === null) {
            $body = [];
        }

        $body['api_username'] = $this->configuration->getUsername();
        $body['api_password'] = $this->configuration->getPassword();

        try {
            $body = json_encode($body, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            unset($body['api_username'], $body['api_password']);

            throw ProvisionFunctionError::create('Could not encode request body', $e)
                ->withData([
                    'request' => $body,
                ]);
        }

        $response = $this->client->request('POST', $endpoint, ['body' => $body]);
        $result = $response->getBody()->getContents();

        $response->getBody()->close();

        if ($result === '') {
            return null;
        }

        return $this->parseResponseData($result);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function parseResponseData(string $result): array
    {
        try {
            $parsedResult = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $ex) {
            throw ProvisionFunctionError::create('Could not decode Provider API Response')
                ->withData([
                    'response' => $result,
                ]);
        }

        if (!$parsedResult) {
            throw ProvisionFunctionError::create('Unknown Provider API Error')
                ->withData([
                    'response' => $result,
                ]);
        }

        if ($error = $this->getResponseErrorMessage($parsedResult)) {
            throw ProvisionFunctionError::create($error)
                ->withData([
                    'response' => $parsedResult,
                ]);
        }

        return $parsedResult;
    }

    /**
     * @param $responseData
     * @return string|null
     */
    private function getResponseErrorMessage($responseData): ?string
    {
        if (!isset($responseData['status']) || $responseData['status'] !== 'error') {
            return null;
        }

        // Set Generic Response message if `message` is not set.
        $errorMessage = $responseData['message'] ?? 'Response Error.';

        $additionalInfo = [];

        if (isset($responseData['additional_infos'])) {
            foreach ($responseData['additional_infos'] as $value) {
                $additionalInfo[] = $value;
            }
        }

        // Return error message with additional info if available.
        return empty($additionalInfo) ? $errorMessage : $errorMessage . ' ' . implode(' ', $additionalInfo);
    }
}
