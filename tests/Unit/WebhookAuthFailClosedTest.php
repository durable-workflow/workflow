<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Workflow\Auth\SignatureAuthenticator;
use Workflow\Auth\TokenAuthenticator;
use Workflow\Auth\WebhookAuthMethod;
use Workflow\Models\StoredWorkflow;
use Workflow\Webhooks;

final class WebhookAuthFailClosedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::resetReported();

        Webhooks::routes('Tests\\Fixtures', __DIR__ . '/../Fixtures');
    }

    protected function tearDown(): void
    {
        self::resetReported();

        parent::tearDown();
    }

    public function testShippedConfigHasNoDefaultMethod(): void
    {
        $previous = getenv('WORKFLOW_WEBHOOKS_AUTH_METHOD');
        putenv('WORKFLOW_WEBHOOKS_AUTH_METHOD');
        unset($_ENV['WORKFLOW_WEBHOOKS_AUTH_METHOD'], $_SERVER['WORKFLOW_WEBHOOKS_AUTH_METHOD']);

        try {
            $config = require dirname(__DIR__, 2) . '/src/config/workflows.php';
        } finally {
            if ($previous !== false) {
                putenv("WORKFLOW_WEBHOOKS_AUTH_METHOD={$previous}");
            }
        }

        $this->assertNull($config['webhook_auth']['method']);
        $this->assertNull(config('workflows.webhook_auth.method'));
    }

    public function testDefaultConfigRejectsUnauthenticatedStart(): void
    {
        $response = $this->postJson('/webhooks/start/test-webhook-workflow');

        $response->assertStatus(503);
        $response->assertJson([
            'message' => 'Webhook authentication is not configured.',
        ]);
        $this->assertSame(0, StoredWorkflow::count());
    }

    public function testDefaultConfigRejectsUnauthenticatedSignal(): void
    {
        config([
            'workflows.webhook_auth.method' => 'none',
        ]);

        $this->postJson('/webhooks/start/test-webhook-workflow')
            ->assertStatus(200);

        config([
            'workflows.webhook_auth.method' => null,
        ]);

        $response = $this->postJson('/webhooks/signal/test-webhook-workflow/1/cancel');

        $response->assertStatus(503);
        $this->assertSame(0, StoredWorkflow::findOrFail(1)->signals()->count());
    }

    public function testBlankMethodIsRefused(): void
    {
        foreach (['', '   ', false, ['token']] as $method) {
            config([
                'workflows.webhook_auth.method' => $method,
            ]);

            $this->postJson('/webhooks/start/test-webhook-workflow')
                ->assertStatus(503);
        }

        $this->assertSame(0, StoredWorkflow::count());
    }

    public function testMissingMethodIsLoggedOnce(): void
    {
        Log::shouldReceive('error')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'WORKFLOW_WEBHOOKS_AUTH_METHOD'));

        foreach ([1, 2] as $attempt) {
            try {
                WebhookAuthMethod::configured();
                $this->fail("Attempt {$attempt} was not refused.");
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
        }
    }

    public function testExplicitMethodIsReturned(): void
    {
        config([
            'workflows.webhook_auth.method' => 'none',
        ]);

        $this->assertSame('none', WebhookAuthMethod::configured());
    }

    public function testTokenAuthWithEmptyTokenRejectsRequestWithoutHeader(): void
    {
        foreach (['', null] as $token) {
            config([
                'workflows.webhook_auth.method' => 'token',
                'workflows.webhook_auth.token.token' => $token,
                'workflows.webhook_auth.token.header' => 'Authorization',
            ]);

            $response = $this->postJson('/webhooks/start/test-webhook-workflow');

            $response->assertStatus(503);
            $response->assertJson([
                'message' => 'Webhook token authentication is not configured.',
            ]);
        }

        $this->assertSame(0, StoredWorkflow::count());
    }

    public function testTokenAuthWithEmptyTokenRejectsRequestWithEmptyHeader(): void
    {
        foreach (['', null] as $token) {
            config([
                'workflows.webhook_auth.method' => 'token',
                'workflows.webhook_auth.token.token' => $token,
                'workflows.webhook_auth.token.header' => 'Authorization',
            ]);

            $this->postJson('/webhooks/start/test-webhook-workflow', [], [
                'Authorization' => '',
            ])->assertStatus(503);
        }

        $this->assertSame(0, StoredWorkflow::count());
    }

    public function testTokenAuthWithEmptyTokenLogsWarning(): void
    {
        config([
            'workflows.webhook_auth.token.token' => '',
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'WORKFLOW_WEBHOOKS_TOKEN'));

        $this->expectException(HttpException::class);

        (new TokenAuthenticator())->validate(Request::create('/webhooks/start/test-webhook-workflow', 'POST'));
    }

    public function testTokenAuthWithValidTokenStartsWorkflow(): void
    {
        config([
            'workflows.webhook_auth.method' => 'token',
            'workflows.webhook_auth.token.token' => 'valid-token',
            'workflows.webhook_auth.token.header' => 'Authorization',
        ]);

        $this->postJson('/webhooks/start/test-webhook-workflow')
            ->assertStatus(401);
        $this->postJson('/webhooks/start/test-webhook-workflow', [], [
            'Authorization' => '',
        ])->assertStatus(401);

        $response = $this->postJson('/webhooks/start/test-webhook-workflow', [], [
            'Authorization' => 'valid-token',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'Workflow started',
        ]);
        $this->assertSame(1, StoredWorkflow::count());
    }

    public function testSignatureAuthWithEmptySecretRejectsRequests(): void
    {
        $payload = json_encode([]);

        foreach (['', null] as $secret) {
            config([
                'workflows.webhook_auth.method' => 'signature',
                'workflows.webhook_auth.signature.secret' => $secret,
                'workflows.webhook_auth.signature.header' => 'X-Signature',
            ]);

            $this->postJson('/webhooks/start/test-webhook-workflow')
                ->assertStatus(503);

            // A signature made with an empty key must not be accepted.
            $this->postJson('/webhooks/start/test-webhook-workflow', [], [
                'X-Signature' => hash_hmac('sha256', $payload, ''),
            ])->assertStatus(503);
        }

        $this->assertSame(0, StoredWorkflow::count());
    }

    public function testSignatureAuthWithEmptySecretLogsWarning(): void
    {
        config([
            'workflows.webhook_auth.signature.secret' => '',
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'WORKFLOW_WEBHOOKS_SECRET'));

        $this->expectException(HttpException::class);

        (new SignatureAuthenticator())->validate(Request::create('/webhooks/start/test-webhook-workflow', 'POST'));
    }

    public function testSignatureAuthWithValidSignatureStartsWorkflow(): void
    {
        config([
            'workflows.webhook_auth.method' => 'signature',
            'workflows.webhook_auth.signature.secret' => 'test-secret',
            'workflows.webhook_auth.signature.header' => 'X-Signature',
        ]);

        $payload = json_encode([]);

        $this->postJson('/webhooks/start/test-webhook-workflow')
            ->assertStatus(401);

        $response = $this->postJson('/webhooks/start/test-webhook-workflow', [], [
            'X-Signature' => hash_hmac('sha256', $payload, 'test-secret'),
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, StoredWorkflow::count());
    }

    public function testExplicitNoneStillAcceptsRequests(): void
    {
        config([
            'workflows.webhook_auth.method' => 'none',
        ]);

        $this->postJson('/webhooks/start/test-webhook-workflow')
            ->assertStatus(200);
        $this->assertSame(1, StoredWorkflow::count());
    }

    private static function resetReported(): void
    {
        $property = new ReflectionProperty(WebhookAuthMethod::class, 'reported');
        $property->setAccessible(true);
        $property->setValue(null, false);
    }
}
