<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\Servers\Pterodactyl;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use Upmind\ProvisionBase\Provider\Contract\ProviderInterface;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionProviders\Servers\Category;
use Upmind\ProvisionProviders\Servers\Data\ChangeRootPasswordParams;
use Upmind\ProvisionProviders\Servers\Data\ConnectionResult;
use Upmind\ProvisionProviders\Servers\Data\CreateParams;
use Upmind\ProvisionProviders\Servers\Data\EmptyResult;
use Upmind\ProvisionProviders\Servers\Data\GetConnectionParams;
use Upmind\ProvisionProviders\Servers\Data\RebootParams;
use Upmind\ProvisionProviders\Servers\Data\ReinstallParams;
use Upmind\ProvisionProviders\Servers\Data\ResizeParams;
use Upmind\ProvisionProviders\Servers\Data\ServerIdentifierParams;
use Upmind\ProvisionProviders\Servers\Data\ServerInfoResult;
use Upmind\ProvisionProviders\Servers\Data\ShutdownParams;
use Upmind\ProvisionProviders\Servers\Pterodactyl\Data\Configuration;

class Provider extends Category implements ProviderInterface
{
    protected Configuration $configuration;
    protected ?Client $client;

    public function __construct(Configuration $configuration, ?Client $client = null)
    {
        $this->configuration = $configuration;
        $this->client = $client;
    }

    public static function aboutProvider(): AboutData
    {
        return AboutData::create()
            ->setName('Pterodactyl')
            ->setDescription('Provision game servers through the Pterodactyl Application API');
    }

    public function create(CreateParams $params): ServerInfoResult
    {
        $limits = $this->resolveLimits(
            $params->memory_mb ?? null,
            $params->cpu_cores ?? null,
            $params->disk_mb ?? null,
            $params->size ?? null
        );
        $locationId = filter_var($params->location, FILTER_VALIDATE_INT);

        if ($locationId === false || $locationId < 1) {
            $this->errorResult('The selected server location is not configured correctly.');
        }

        $userId = $this->resolveUser($params);
        $created = $this->request('POST', 'servers', [
            'name' => $params->label,
            'user' => $userId,
            'egg' => $this->configuration->egg_id,
            'docker_image' => $params->image,
            'startup' => $this->configuration->startup,
            'environment' => $this->configurationMap($this->configuration->environment ?? null, 'environment'),
            'limits' => [
                'memory' => $limits['memory_mb'],
                'swap' => 0,
                'disk' => $limits['disk_mb'],
                'io' => 500,
                'cpu' => $limits['cpu_cores'] * 100,
            ],
            'feature_limits' => [
                'databases' => $this->configuration->database_limit ?? 0,
                'allocations' => $this->configuration->allocation_limit ?? 0,
                'backups' => $this->configuration->backup_limit ?? 0,
            ],
            'deploy' => [
                'locations' => [$locationId],
                'dedicated_ip' => false,
                'port_range' => [],
            ],
            'start_on_completion' => true,
        ]);

        $createdAttributes = $this->attributes($created);
        $serverId = $createdAttributes['id'] ?? null;

        if (!is_int($serverId) && !(is_string($serverId) && ctype_digit($serverId))) {
            $this->errorResult('The panel created the server but did not return its identifier.');
        }

        return $this->getInfo(ServerIdentifierParams::create([
            'instance_id' => (string) $serverId,
        ]));
    }

    public function getInfo(ServerIdentifierParams $params): ServerInfoResult
    {
        $server = $this->request('GET', $this->serverPath($params->instance_id), null, [
            'include' => 'allocations,node,egg',
        ]);

        return $this->serverInfo($server);
    }

    public function getConnection(GetConnectionParams $params): ConnectionResult
    {
        $server = $this->request('GET', $this->serverPath($params->instance_id));
        $attributes = $this->attributes($server);
        $identifier = $attributes['identifier'] ?? null;

        if (!is_string($identifier) || $identifier === '') {
            $this->errorResult('The control panel did not return a connection identifier.');
        }

        return ConnectionResult::create()
            ->setType(ConnectionResult::TYPE_REDIRECT)
            ->setRedirectUrl(rtrim($this->configuration->panel_url, '/') . '/server/' . rawurlencode($identifier));
    }

    public function resize(ResizeParams $params): ServerInfoResult
    {
        $server = $this->request('GET', $this->serverPath($params->instance_id));
        $attributes = $this->attributes($server);
        $allocation = filter_var($attributes['allocation'] ?? null, FILTER_VALIDATE_INT);
        $currentLimits = is_array($attributes['limits'] ?? null) ? $attributes['limits'] : [];
        $currentFeatures = is_array($attributes['feature_limits'] ?? null) ? $attributes['feature_limits'] : [];
        $currentCpuPercent = filter_var($currentLimits['cpu'] ?? 0, FILTER_VALIDATE_INT);

        if ($allocation === false || $allocation < 1) {
            $this->errorResult('The control panel did not return the server allocation.');
        }
        if ($currentCpuPercent === false || $currentCpuPercent < 0) {
            $this->errorResult('The control panel returned an invalid CPU limit.');
        }

        $limits = $this->resolveLimits(
            $params->memory_mb ?? null,
            $params->cpu_cores ?? null,
            $params->disk_mb ?? null,
            $params->size ?? null,
            [
                'memory_mb' => (int) ($currentLimits['memory'] ?? 0),
                'cpu_cores' => (int) ceil($currentCpuPercent / 100),
                'disk_mb' => (int) ($currentLimits['disk'] ?? 0),
            ],
            true
        );

        $this->request('PATCH', $this->serverPath($params->instance_id) . '/build', [
            'allocation' => $allocation,
            'limits' => [
                'memory' => $limits['memory_mb'],
                'swap' => (int) ($currentLimits['swap'] ?? 0),
                'disk' => $limits['disk_mb'],
                'io' => (int) ($currentLimits['io'] ?? 500),
                'cpu' => $limits['cpu_limit_changed']
                    ? $limits['cpu_cores'] * 100
                    : $currentCpuPercent,
            ],
            'feature_limits' => [
                'databases' => (int) ($currentFeatures['databases'] ?? 0),
                'allocations' => (int) ($currentFeatures['allocations'] ?? 0),
                'backups' => (int) ($currentFeatures['backups'] ?? 0),
            ],
        ]);

        return $this->getInfo(ServerIdentifierParams::create([
            'instance_id' => $params->instance_id,
        ]));
    }

    public function reinstall(ReinstallParams $params): ServerInfoResult
    {
        $server = $this->getInfo(ServerIdentifierParams::create([
            'instance_id' => $params->instance_id,
        ]));

        if ($server->image !== $params->image) {
            $this->errorResult('The selected image does not match the image currently assigned to this server.');
        }

        $this->request('POST', $this->serverPath($params->instance_id) . '/reinstall');

        return $this->getInfo(ServerIdentifierParams::create([
            'instance_id' => $params->instance_id,
        ]));
    }

    public function reboot(RebootParams $params): ServerInfoResult
    {
        $this->errorResult('Power operations are not available through an Application API key.');
    }

    public function shutdown(ShutdownParams $params): ServerInfoResult
    {
        $this->errorResult('Power operations are not available through an Application API key.');
    }

    public function powerOn(ServerIdentifierParams $params): ServerInfoResult
    {
        $this->errorResult('Power operations are not available through an Application API key.');
    }

    public function suspend(ServerIdentifierParams $params): ServerInfoResult
    {
        $this->request('POST', $this->serverPath($params->instance_id) . '/suspend');

        return $this->getInfo($params);
    }

    public function unsuspend(ServerIdentifierParams $params): ServerInfoResult
    {
        $this->request('POST', $this->serverPath($params->instance_id) . '/unsuspend');

        return $this->getInfo($params);
    }

    public function changeRootPassword(ChangeRootPasswordParams $params): ServerInfoResult
    {
        $this->errorResult('Root password changes are not supported for game servers.');
    }

    public function attachRecoveryIso(ServerIdentifierParams $params): ServerInfoResult
    {
        $this->errorResult('Recovery media is not supported for game servers.');
    }

    public function detachRecoveryIso(ServerIdentifierParams $params): ServerInfoResult
    {
        $this->errorResult('Recovery media is not supported for game servers.');
    }

    public function terminate(ServerIdentifierParams $params): EmptyResult
    {
        $this->request('DELETE', $this->serverPath($params->instance_id));

        return EmptyResult::create();
    }

    private function resolveUser(CreateParams $params): int
    {
        $customerIdentifier = $params->customer_identifier ?? null;

        if (is_numeric($customerIdentifier) && (int) $customerIdentifier > 0) {
            $user = $this->request('GET', 'users/' . (int) $customerIdentifier);
            $attributes = $this->attributes($user);

            return (int) $attributes['id'];
        }

        $users = $this->request('GET', 'users', null, [
            'filter' => ['email' => $params->email],
        ]);
        $records = $users['data'] ?? null;

        if (!is_array($records)) {
            $this->errorResult('The control panel returned incomplete customer data.');
        }

        foreach ($records as $record) {
            $attributes = is_array($record) && is_array($record['attributes'] ?? null)
                ? $record['attributes']
                : [];
            $email = $attributes['email'] ?? null;

            if (is_string($email) && strcasecmp(trim($email), trim($params->email)) === 0) {
                $userId = filter_var($attributes['id'] ?? null, FILTER_VALIDATE_INT);
                if ($userId === false || $userId < 1) {
                    $this->errorResult('The control panel returned an invalid customer identifier.');
                }

                return $userId;
            }
        }

        if ($records !== []) {
            $this->errorResult('The control panel returned users that do not exactly match the customer email address.');
        }

        [$firstName, $lastName] = $this->splitName($params->customer_name ?? null);
        $username = $this->makeUsername($params->email);

        $user = $this->request('POST', 'users', [
            'email' => $params->email,
            'username' => $username,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ]);
        $attributes = $this->attributes($user);

        return (int) $attributes['id'];
    }

    /**
     * @return array{memory_mb:int, cpu_cores:int, disk_mb:int, cpu_limit_changed:bool}
     */
    private function resolveLimits(
        int|string|null $memoryMb,
        int|string|null $cpuCores,
        int|string|null $diskMb,
        ?string $size,
        array $fallback = [],
        bool $allowZeroFallback = false
    ): array {
        $sizes = $this->configurationMap($this->configuration->sizes ?? null, 'sizes');
        $preset = [];
        if ($size !== null && $size !== '') {
            if (!is_array($sizes[$size] ?? null)) {
                $this->errorResult('The selected server size is not configured.');
            }
            $preset = $sizes[$size];
        }

        $limits = [
            'memory_mb' => $memoryMb ?? $preset['memory_mb'] ?? $fallback['memory_mb'] ?? null,
            'cpu_cores' => $cpuCores ?? $preset['cpu_cores'] ?? $fallback['cpu_cores'] ?? null,
            'disk_mb' => $diskMb ?? $preset['disk_mb'] ?? $fallback['disk_mb'] ?? null,
        ];

        foreach ($limits as $key => $value) {
            $zeroFallbackAllowed = $allowZeroFallback
                && !isset($preset[$key])
                && array_key_exists($key, $fallback)
                && is_numeric($fallback[$key])
                && (float) $fallback[$key] === 0.0;

            if (!is_numeric($value)
                || (float) $value < 0
                || ((float) $value === 0.0 && !$zeroFallbackAllowed)
                || floor((float) $value) !== (float) $value
            ) {
                $this->errorResult('Choose a server size with valid memory, CPU, and disk limits.');
            }
        }

        return [
            'memory_mb' => (int) $limits['memory_mb'],
            'cpu_cores' => (int) $limits['cpu_cores'],
            'disk_mb' => (int) $limits['disk_mb'],
            'cpu_limit_changed' => isset($preset['cpu_cores'])
                || ($cpuCores !== null && (int) $cpuCores !== (int) ($fallback['cpu_cores'] ?? $cpuCores)),
        ];
    }

    private function serverInfo(array $server): ServerInfoResult
    {
        $attributes = $this->attributes($server);
        $relationships = is_array($server['relationships'] ?? null)
            ? $server['relationships']
            : (is_array($server['data']['relationships'] ?? null)
                ? $server['data']['relationships']
                : (is_array($attributes['relationships'] ?? null)
                    ? $attributes['relationships']
                    : []));
        $node = $this->relationshipAttributes($relationships, 'node');
        $egg = $this->relationshipAttributes($relationships, 'egg');
        $allocations = $relationships['allocations']['data'] ?? [];
        $allocation = $this->defaultAllocation(
            is_array($allocations) ? $allocations : [],
            $attributes['allocation'] ?? null
        );
        $limits = is_array($attributes['limits'] ?? null) ? $attributes['limits'] : [];
        $features = is_array($attributes['feature_limits'] ?? null) ? $attributes['feature_limits'] : [];
        $suspended = (bool) ($attributes['suspended'] ?? (($attributes['status'] ?? null) === 'suspended'));
        $status = (string) ($attributes['status'] ?? '');
        $memory = $limits['memory'] ?? null;
        $cpuPercent = $limits['cpu'] ?? null;
        $disk = $limits['disk'] ?? null;
        $container = is_array($attributes['container'] ?? null) ? $attributes['container'] : [];
        $image = $container['image']
            ?? $attributes['docker_image']
            ?? $egg['name']
            ?? null;

        if (!isset($attributes['id'], $attributes['name'])
            || !is_numeric($memory) || !is_numeric($cpuPercent) || !is_numeric($disk)
            || !is_string($image) || $image === ''
        ) {
            $this->errorResult('The control panel returned incomplete server data.');
        }

        $memory = (int) $memory;
        $cpuPercent = (int) $cpuPercent;
        $cpu = $cpuPercent > 0 ? (int) ceil($cpuPercent / 100) : 0;
        $disk = (int) $disk;
        $locationId = $node['location_id'] ?? $attributes['location_id'] ?? null;

        if (!is_int($locationId) && !(is_string($locationId) && $locationId !== '')) {
            $this->errorResult('The control panel did not return the server location.');
        }

        $allocationAlias = isset($allocation['alias']) && $allocation['alias'] !== ''
            ? (string) $allocation['alias']
            : null;
        $allocationIp = isset($allocation['ip']) && $allocation['ip'] !== ''
            ? (string) $allocation['ip']
            : null;
        $allocationPort = filter_var($allocation['port'] ?? null, FILTER_VALIDATE_INT);

        $result = ServerInfoResult::create()
            ->setInstanceId((string) $attributes['id'])
            ->setState($suspended ? 'suspended' : ($status !== '' ? $status : 'ready'))
            ->setSuspended($suspended)
            ->setLabel((string) $attributes['name'])
            ->setHostname($allocationAlias)
            ->setIpAddress($allocationIp)
            ->setImage((string) $image)
            ->setSize(sprintf(
                '%s vCPU / %s MB RAM / %s MB disk',
                $cpu > 0 ? (string) $cpu : 'Unlimited',
                $memory > 0 ? (string) $memory : 'Unlimited',
                $disk > 0 ? (string) $disk : 'Unlimited'
            ))
            ->setMemoryMb($memory)
            ->setCpuCores($cpu)
            ->setDiskMb($disk)
            ->setLocation((string) $locationId)
            ->setNode(isset($node['name']) ? (string) $node['name'] : null)
            ->setVirtualizationType('container')
            ->setCustomerIdentifier($attributes['user'] ?? $attributes['owner_id'] ?? null)
            ->setMetadata([
                'egg_id' => $attributes['egg'] ?? null,
                'database_limit' => $features['databases'] ?? null,
                'allocation_limit' => $features['allocations'] ?? null,
                'backup_limit' => $features['backups'] ?? null,
                'allocation_port' => $allocationPort !== false ? $allocationPort : null,
            ]);

        $createdAt = $this->formatDate($attributes['created_at'] ?? null);
        if ($createdAt !== null) {
            $result->setCreatedAt($createdAt);
        }

        $updatedAt = $this->formatDate($attributes['updated_at'] ?? null);
        if ($updatedAt !== null) {
            $result->setUpdatedAt($updatedAt);
        }

        return $result;
    }

    private function defaultAllocation(array $allocations, mixed $defaultId): array
    {
        foreach ($allocations as $allocation) {
            $attributes = $allocation['attributes'] ?? [];
            if (is_array($attributes) && isset($attributes['id']) && (string) $attributes['id'] === (string) $defaultId) {
                return $attributes;
            }
        }

        $first = $allocations[0]['attributes'] ?? [];

        return is_array($first) ? $first : [];
    }

    private function request(string $method, string $path, ?array $body = null, ?array $query = null): array
    {
        $options = [];

        if ($body !== null) {
            $options['json'] = $body;
        }
        if ($query !== null) {
            $options['query'] = $query;
        }

        try {
            $response = $this->client()->request($method, $path, $options);
        } catch (GuzzleException $exception) {
            $this->errorResult('Could not connect to the control panel.', [], [
                'exception_type' => $exception::class,
            ]);
        }

        $status = $response->getStatusCode();
        $responseBody = (string) $response->getBody();
        $response->getBody()->rewind();

        if ($status < 200 || $status >= 300) {
            $errorData = json_decode($responseBody, true);

            $this->errorResult(
                sprintf('The control panel request failed (HTTP %d).', $status),
                [],
                [
                    'http_status' => $status,
                    'response' => is_array($errorData) ? $this->redactData($errorData) : [],
                ]
            );
        }

        if ($responseBody === '') {
            return [];
        }

        $data = json_decode($responseBody, true);
        if (!is_array($data)) {
            $this->errorResult('The control panel returned an invalid response.', [], [
                'http_status' => $status,
            ]);
        }

        return $data;
    }

    private function client(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $stack = HandlerStack::create();
        $stack->push(Middleware::tap(
            function (RequestInterface $request): void {
                $this->getLogger()->debug('Pterodactyl API request', [
                    'method' => $request->getMethod(),
                    'url' => $this->safeRequestUrl($request),
                    'body' => $this->safeBody((string) $request->getBody()),
                    'authorization' => '[REDACTED]',
                ]);
                $request->getBody()->rewind();
            },
            function (RequestInterface $request, array $options, PromiseInterface $response): void {
                $response->then(
                    function (ResponseInterface $response) use ($request): void {
                        $this->getLogger()->debug('Pterodactyl API response', [
                            'method' => $request->getMethod(),
                            'url' => $this->safeRequestUrl($request),
                            'http_status' => $response->getStatusCode(),
                            'body' => $this->safeBody((string) $response->getBody()),
                        ]);
                        $response->getBody()->rewind();
                    },
                    function (mixed $reason) use ($request): void {
                        $this->getLogger()->debug('Pterodactyl API request failed before a response was received', [
                            'method' => $request->getMethod(),
                            'url' => $this->safeRequestUrl($request),
                            'error_type' => $reason instanceof Throwable ? $reason::class : 'Unknown request failure',
                        ]);
                    }
                );
            }
        ));

        $this->client = new Client([
            'handler' => $stack,
            'base_uri' => rtrim($this->configuration->panel_url, '/') . '/api/application/',
            'headers' => [
                'Authorization' => 'Bearer ' . $this->configuration->application_api_key,
                'Accept' => 'Application/vnd.pterodactyl.v1+json',
                'Content-Type' => 'application/json',
            ],
            'connect_timeout' => 10,
            'timeout' => 30,
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        return $this->client;
    }

    private function serverPath(string $instanceId): string
    {
        if ($instanceId === '' || !ctype_digit($instanceId) || (int) $instanceId < 1) {
            $this->errorResult('The server identifier is invalid.');
        }

        return 'servers/' . $instanceId;
    }

    /**
     * @return array<string, mixed>
     */
    private function configurationMap(mixed $value, string $field): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            $this->errorResult(sprintf('The configured %s must be a JSON object.', $field));
        }

        try {
            $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->errorResult(
                sprintf('The configured %s must be a valid JSON object.', $field),
                [],
                [],
                $exception
            );
        }

        if (!$decoded instanceof \stdClass) {
            $this->errorResult(sprintf('The configured %s must be a JSON object.', $field));
        }

        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    private function attributes(array $resource): array
    {
        $attributes = $resource['attributes'] ?? $resource['data']['attributes'] ?? null;

        if (!is_array($attributes)) {
            $this->errorResult('The control panel returned incomplete server data.');
        }

        return $attributes;
    }

    private function relationshipAttributes(array $relationships, string $name): array
    {
        $relationship = $relationships[$name] ?? [];
        $attributes = $relationship['attributes'] ?? $relationship['data']['attributes'] ?? null;

        return is_array($attributes) ? $attributes : [];
    }

    private function splitName(?string $name): array
    {
        $name = trim((string) $name);
        if ($name === '') {
            return ['Customer', 'Account'];
        }

        $parts = preg_split('/\s+/', $name, 2) ?: [];
        return [
            ($parts[0] ?? '') !== '' ? $parts[0] : 'Customer',
            isset($parts[1]) && $parts[1] !== '' ? $parts[1] : 'Account',
        ];
    }

    private function safeRequestUrl(RequestInterface $request): string
    {
        return (string) $request->getUri()->withUserInfo('')->withQuery('')->withFragment('');
    }

    private function makeUsername(string $email): string
    {
        $localPart = strtolower((string) strtok($email, '@'));
        $username = preg_replace('/[^a-z0-9_-]/', '', $localPart) ?: 'customer';
        $username = substr($username, 0, 40);

        if (strlen($username) < 3) {
            $username = 'customer';
        }

        return $username . bin2hex(random_bytes(3));
    }

    private function formatDate(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private function safeBody(string $body): string
    {
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return $body === '' ? '' : '[non-JSON body omitted]';
        }

        $safe = $this->redactData($data);

        return json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '[unavailable]';
    }

    private function redactData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(
                '/password|token|secret|api[_-]?key|authorization|^environment$|email|first[_-]?name|last[_-]?name|username/i',
                $key
            )) {
                $data[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redactData($value);
            }
        }

        return $data;
    }
}
