<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;
use Tests\TestCase;
use Workflow\V2\Support\CommandIntent;

final class V2ActivityEffectOutcomeContractTest extends TestCase
{
    private object $authenticatedConsumer;

    private FixtureEffectOutcomeConsumer $consumer;

    private array $binding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authenticatedConsumer = new stdClass();
        $this->consumer = new FixtureEffectOutcomeConsumer(DB::connection(), $this->authenticatedConsumer);
        $this->binding = [
            'consumer' => FixtureEffectOutcomeConsumer::REGISTRATION,
            'namespace' => 'payments',
            'instance_id' => 'order',
            'run_id' => 'original-run',
            'execution_id' => 'charge',
            'receipt_id' => 'admitted-receipt',
            'provider_operation_id' => 'original-provider-operation',
            'intent_digest' => hash('sha256', CommandIntent::canonical([
                'cents' => 500,
                'currency' => 'USD',
            ])),
        ];
        Schema::create(FixtureEffectOutcomeConsumer::TABLE, static function (Blueprint $table): void {
            $table->char('binding_digest', 64)
                ->primary();
            $table->unsignedBigInteger('attempt_expires_at');
            $table->char('outcome_digest', 64)
                ->nullable();
        });
        DB::table(FixtureEffectOutcomeConsumer::TABLE)->insert([
            'binding_digest' => FixtureEffectOutcomeConsumer::bindingDigest($this->binding),
            'attempt_expires_at' => now()
                ->addSecond()
                ->getTimestamp(),
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(FixtureEffectOutcomeConsumer::TABLE);

        parent::tearDown();
    }

    public function testAuthorizedAcknowledgementCanSettleOnceAfterClaimExpiry(): void
    {
        $this->travel(2)
            ->seconds();
        $receipts = DB::table(FixtureEffectOutcomeConsumer::TABLE);
        self::assertLessThanOrEqual(now()->getTimestamp(), $receipts->value('attempt_expires_at'));

        $outcome = [
            'status' => 'paid',
        ];
        self::assertSame(
            'recorded',
            $this->consumer->acknowledge($this->authenticatedConsumer, $this->binding, $outcome)
        );
        self::assertSame(
            'already-recorded',
            $this->consumer->acknowledge($this->authenticatedConsumer, $this->binding, $outcome)
        );
        self::assertSame('conflict', $this->consumer->acknowledge($this->authenticatedConsumer, $this->binding, [
            'status' => 'declined',
        ]));
        self::assertSame(hash('sha256', CommandIntent::canonical($outcome)), $receipts->value('outcome_digest'));
        self::assertSame(1, $receipts->count());
    }

    public function testAcknowledgementRequiresTheAuthenticatedConsumerAndEveryOriginalBinding(): void
    {
        $outcome = [
            'status' => 'paid',
        ];
        self::assertSame('refused', $this->consumer->acknowledge(new stdClass(), $this->binding, $outcome));
        foreach (array_keys($this->binding) as $field) {
            $changed = array_replace($this->binding, [
                $field => 'different',
            ]);
            self::assertSame(
                'refused',
                $this->consumer->acknowledge($this->authenticatedConsumer, $changed, $outcome),
                $field
            );
        }
        $changedCase = array_replace($this->binding, [
            'namespace' => 'PAYMENTS',
        ]);
        self::assertSame('refused', $this->consumer->acknowledge($this->authenticatedConsumer, $changedCase, $outcome));
        $incomplete = $this->binding;
        unset($incomplete['execution_id']);
        self::assertSame('refused', $this->consumer->acknowledge($this->authenticatedConsumer, $incomplete, $outcome));

        $receipts = DB::table(FixtureEffectOutcomeConsumer::TABLE);
        self::assertSame(1, $receipts->count());
        self::assertNull($receipts->value('outcome_digest'));
    }

    protected function startQueueWorkersAutomatically(): bool
    {
        return false;
    }
}

/** An existing authenticated consumer and its outcome-only compare-and-set for these vectors. */
final class FixtureEffectOutcomeConsumer
{
    public const TABLE = 'fixture_effect_outcome_receipts';

    public const REGISTRATION = 'fixture.payments';

    private const BINDINGS = [
        'consumer', 'namespace', 'instance_id', 'run_id', 'execution_id', 'receipt_id', 'provider_operation_id', 'intent_digest',
    ];

    public function __construct(
        private readonly Connection $writer,
        private readonly object $registeredConsumer,
    ) {
    }

    public static function bindingDigest(array $binding): string
    {
        return hash('sha256', CommandIntent::canonical($binding));
    }

    public function acknowledge(object $authenticatedConsumer, array $binding, array $outcome): string
    {
        if ($authenticatedConsumer !== $this->registeredConsumer || count($binding) !== count(self::BINDINGS)
            || ($binding['consumer'] ?? null) !== self::REGISTRATION) {
            return 'refused';
        }
        foreach (self::BINDINGS as $field) {
            if (! is_string($binding[$field] ?? null) || $binding[$field] === '') {
                return 'refused';
            }
        }

        $digest = hash('sha256', CommandIntent::canonical($outcome));
        $receipt = $this->writer->table(self::TABLE)->where('binding_digest', self::bindingDigest($binding));
        if ((clone $receipt)->whereNull('outcome_digest')->update([
            'outcome_digest' => $digest,
        ]) === 1) {
            return 'recorded';
        }
        $stored = $receipt->value('outcome_digest');
        if (! is_string($stored)) {
            return 'refused';
        }

        return hash_equals($stored, $digest) ? 'already-recorded' : 'conflict';
    }
}
