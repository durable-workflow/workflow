<?php

declare(strict_types=1);

namespace Workflow\V2\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\Traits\ResolvesStorageConnection;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\CommandStatus;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Support\BridgeCommandIdentity;
use Workflow\V2\Support\CommandRequestIdentity;
use Workflow\V2\Support\CommandSequence;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\MessageStreamCursor;
use Workflow\V2\Support\RunPayloadProtection;
use Workflow\V2\Support\ServiceCallEffectIdentity;

class WorkflowCommand extends Model
{
    use ResolvesStorageConnection;

    use HasUlids;

    private const MESSAGE_COMMAND_TYPES = ['signal', 'update'];

    public $incrementing = false;

    protected $table = 'workflow_commands';

    protected $guarded = [];

    protected $keyType = 'string';

    protected $hidden = ['observability_context'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $casts = [
        'command_type' => CommandType::class,
        'status' => CommandStatus::class,
        'outcome' => CommandOutcome::class,
        'command_sequence' => 'integer',
        'message_sequence' => 'integer',
        'context' => 'array',
        'observability_context' => 'array',
        'accepted_at' => 'datetime',
        'applied_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    /**
     * The last inline payload this instance decoded, with its codec.
     *
     * @var array{string, ?string, array<string, mixed>|null}|null
     */
    private ?array $decodedInlinePayload = null;

    /**
     * @param array<string, mixed> $attributes
     */
    public static function record(WorkflowInstance $instance, ?WorkflowRun $run, array $attributes): self
    {
        if (isset($attributes['context']['protected_signal']) && RunPayloadProtection::version($run) === null) {
            // A refusal before run creation may still own an authenticated
            // signal-with-start receipt, with no business payload or run row.
            $protectedIntakeRefusal = $run === null
                && ($attributes['command_type'] ?? null) === CommandType::Signal->value
                && ($attributes['status'] ?? null) === CommandStatus::Rejected->value
                && ($attributes['context']['intake']['mode'] ?? null) === 'signal_with_start'
                && ($attributes['payload'] ?? null) === null;
            if (! $protectedIntakeRefusal) {
                unset($attributes['context']['protected_signal']);
            }
        }
        if (isset($attributes['context']['protected_update']) && RunPayloadProtection::version($run) === null) {
            unset($attributes['context']['protected_update']);
        }
        $attributes = self::withRequestIdentity($instance, $attributes);

        if ($run !== null) {
            $attributes['command_sequence'] ??= CommandSequence::reserveNext($run);
        }

        if (in_array($attributes['command_type'] ?? null, self::MESSAGE_COMMAND_TYPES, true)) {
            $attributes['message_sequence'] ??= MessageStreamCursor::reserveNextSequence($instance);
        }

        $targetScope = is_string($attributes['target_scope'] ?? null)
            ? $attributes['target_scope']
            : 'instance';

        if ($targetScope === 'run' && $run !== null) {
            $attributes['requested_workflow_run_id'] ??= $run->id;
        }

        if ($run !== null) {
            $attributes['resolved_workflow_run_id'] ??= $run->id;
        }

        $attributes['workflow_instance_id'] ??= $instance->id;
        $attributes['workflow_run_id'] ??= $run?->id;
        $attributes['workflow_class'] ??= $run?->workflow_class ?? $instance->workflow_class;
        $attributes['workflow_type'] ??= $run?->workflow_type ?? $instance->workflow_type;

        /** @var self $command */
        $command = static::query()->create($attributes);

        return $command;
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(
            ConfiguredV2Models::resolve('instance_model', WorkflowInstance::class),
            'workflow_instance_id',
        );
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ConfiguredV2Models::resolve('run_model', WorkflowRun::class), 'workflow_run_id');
    }

    public function historyEvents(): HasMany
    {
        return $this->hasMany(
            ConfiguredV2Models::resolve('history_event_model', WorkflowHistoryEvent::class),
            'workflow_command_id',
        );
    }

    public function updateRecord(): HasOne
    {
        return $this->hasOne(
            ConfiguredV2Models::resolve('update_model', WorkflowUpdate::class),
            'workflow_command_id',
        );
    }

    public function signalRecord(): HasOne
    {
        return $this->hasOne(
            ConfiguredV2Models::resolve('signal_model', WorkflowSignal::class),
            'workflow_command_id',
        );
    }

    /**
     * @return array<int, mixed>
     */
    public function payloadArguments(): array
    {
        $payload = $this->payloadData();

        if (! is_array($payload)) {
            return [];
        }

        if (array_key_exists('arguments', $payload) && is_array($payload['arguments'])) {
            /** @var array<int|string, mixed> $arguments */
            $arguments = $payload['arguments'];

            return array_is_list($arguments)
                ? $arguments
                : array_values($arguments);
        }

        /** @var array<int, mixed> $arguments */
        $arguments = $payload;

        return $arguments;
    }

    public function targetName(): ?string
    {
        $protectedInput = $this->protectedInput();
        if ($protectedInput !== null) {
            return $protectedInput['name'];
        }

        if ($this->startPayloadProtectionVersion() !== null) {
            return null;
        }

        if (is_string($this->payload) && ExternalPayloads::isStoredReference($this->payload)) {
            $name = $this->commandContext()['signal_name'] ?? null;

            return is_string($name) && $name !== '' ? $name : null;
        }

        $payload = $this->payloadData();

        if (! is_array($payload)) {
            return null;
        }

        $targetName = $payload['name'] ?? null;

        return is_string($targetName) && $targetName !== ''
            ? $targetName
            : null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function validationErrors(): array
    {
        $protectedInput = $this->protectedInput();
        if ($protectedInput !== null) {
            return $protectedInput['validation_errors'];
        }

        if ($this->startPayloadProtectionVersion() !== null) {
            return [];
        }

        $payload = $this->payloadData();
        $errors = is_array($payload) ? ($payload['validation_errors'] ?? null) : null;

        if (! is_array($errors)) {
            return [];
        }

        $normalized = [];

        foreach ($errors as $field => $messages) {
            if (! is_string($field) || ! is_array($messages)) {
                continue;
            }

            $normalizedMessages = array_values(array_filter(
                $messages,
                static fn (mixed $message): bool => is_string($message) && $message !== '',
            ));

            if ($normalizedMessages === []) {
                continue;
            }

            $normalized[$field] = $normalizedMessages;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    public function commandContext(): array
    {
        return is_array($this->context)
            ? $this->context
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function publicContext(): array
    {
        $workflow = $this->commandContext()['workflow'] ?? null;
        $intake = $this->commandContext()['intake'] ?? null;
        $principal = $this->commandContext()['principal'] ?? null;

        $publicWorkflow = is_array($workflow)
            ? array_filter([
                'parent_instance_id' => is_string($workflow['parent_instance_id'] ?? null)
                    ? $workflow['parent_instance_id']
                    : null,
                'parent_run_id' => is_string($workflow['parent_run_id'] ?? null)
                    ? $workflow['parent_run_id']
                    : null,
                'sequence' => is_int($workflow['sequence'] ?? null)
                    ? $workflow['sequence']
                    : null,
                'child_call_id' => is_string($workflow['child_call_id'] ?? null)
                    ? $workflow['child_call_id']
                    : null,
            ], static fn (mixed $value): bool => $value !== null)
            : [];

        $publicIntake = is_array($intake)
            ? array_filter([
                'mode' => is_string($intake['mode'] ?? null)
                    ? $intake['mode']
                    : null,
                'group_id' => is_string($intake['group_id'] ?? null)
                    ? $intake['group_id']
                    : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '')
            : [];

        $publicPrincipal = is_array($principal)
            ? array_filter([
                'type' => is_string($principal['type'] ?? null)
                    ? $principal['type']
                    : null,
                'id' => is_string($principal['id'] ?? null)
                    ? $principal['id']
                    : null,
                'label' => is_string($principal['label'] ?? null)
                    ? $principal['label']
                    : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '')
            : [];

        return array_filter([
            'workflow' => $publicWorkflow === [] ? null : $publicWorkflow,
            'intake' => $publicIntake === [] ? null : $publicIntake,
            'principal' => $publicPrincipal === [] ? null : $publicPrincipal,
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function principalType(): ?string
    {
        $principal = $this->commandContext()['principal'] ?? null;

        return is_array($principal) && is_string($principal['type'] ?? null)
            ? $principal['type']
            : null;
    }

    public function principalId(): ?string
    {
        $principal = $this->commandContext()['principal'] ?? null;

        return is_array($principal) && is_string($principal['id'] ?? null)
            ? $principal['id']
            : null;
    }

    public function principalLabel(): ?string
    {
        $principal = $this->commandContext()['principal'] ?? null;

        return is_array($principal) && is_string($principal['label'] ?? null)
            ? $principal['label']
            : null;
    }

    public function callerLabel(): ?string
    {
        $caller = $this->commandContext()['caller'] ?? null;

        return is_array($caller) && is_string($caller['label'] ?? null)
            ? $caller['label']
            : null;
    }

    public function authStatus(): ?string
    {
        $auth = $this->commandContext()['auth'] ?? null;

        return is_array($auth) && is_string($auth['status'] ?? null)
            ? $auth['status']
            : null;
    }

    public function authMethod(): ?string
    {
        $auth = $this->commandContext()['auth'] ?? null;

        return is_array($auth) && is_string($auth['method'] ?? null)
            ? $auth['method']
            : null;
    }

    public function requestMethod(): ?string
    {
        $request = $this->commandContext()['request'] ?? null;

        return is_array($request) && is_string($request['method'] ?? null)
            ? $request['method']
            : null;
    }

    public function requestPath(): ?string
    {
        $request = $this->commandContext()['request'] ?? null;

        return is_array($request) && is_string($request['path'] ?? null)
            ? $request['path']
            : null;
    }

    public function requestRouteName(): ?string
    {
        $request = $this->commandContext()['request'] ?? null;

        return is_array($request) && is_string($request['route_name'] ?? null)
            ? $request['route_name']
            : null;
    }

    public function requestFingerprint(): ?string
    {
        $request = $this->commandContext()['request'] ?? null;

        return is_array($request) && is_string($request['fingerprint'] ?? null)
            ? $request['fingerprint']
            : null;
    }

    public function requestId(): ?string
    {
        if (CommandRequestIdentity::supports($this->command_type)) {
            return CommandRequestIdentity::fromCommand($this);
        }

        $targeted = $this->commandContext()['fault_backoff_repair'] ?? null;
        if ($this->command_type === CommandType::Repair && is_string($targeted['request_id'] ?? null)) {
            return $targeted['request_id'];
        }

        if (is_string($this->request_id ?? null) && $this->request_id !== '') {
            return $this->request_id;
        }

        $request = $this->commandContext()['request'] ?? null;

        return is_array($request) && is_string($request['request_id'] ?? null)
            ? $request['request_id']
            : null;
    }

    /**
     * Canonical intent recorded at admission for keyed signals and updates.
     * Receipts recorded before intent digests existed return null.
     */
    public function intentDigest(): ?string
    {
        $digest = $this->intent_digest ?? null;

        return is_string($digest) && $digest !== '' ? $digest : null;
    }

    public function requestedRunId(): ?string
    {
        if (is_string($this->requested_workflow_run_id ?? null) && $this->requested_workflow_run_id !== '') {
            return $this->requested_workflow_run_id;
        }

        if ($this->target_scope !== 'run') {
            return null;
        }

        return is_string($this->workflow_run_id ?? null) && $this->workflow_run_id !== ''
            ? $this->workflow_run_id
            : null;
    }

    public function resolvedRunId(): ?string
    {
        if (is_string($this->resolved_workflow_run_id ?? null) && $this->resolved_workflow_run_id !== '') {
            return $this->resolved_workflow_run_id;
        }

        if ($this->target_scope === 'run' && $this->rejection_reason === 'selected_run_not_current') {
            return null;
        }

        return is_string($this->workflow_run_id ?? null) && $this->workflow_run_id !== ''
            ? $this->workflow_run_id
            : null;
    }

    public function correlationId(): ?string
    {
        $request = $this->commandContext()['request'] ?? null;

        return is_array($request) && is_string($request['correlation_id'] ?? null)
            ? $request['correlation_id']
            : null;
    }

    public function intakeMode(): ?string
    {
        $intake = $this->commandContext()['intake'] ?? null;

        return is_array($intake) && is_string($intake['mode'] ?? null)
            ? $intake['mode']
            : null;
    }

    public function intakeGroupId(): ?string
    {
        $intake = $this->commandContext()['intake'] ?? null;

        return is_array($intake) && is_string($intake['group_id'] ?? null)
            ? $intake['group_id']
            : null;
    }

    public function commandReason(): ?string
    {
        if ($this->status === CommandStatus::Rejected) {
            return is_string($this->rejection_reason) && $this->rejection_reason !== ''
                ? $this->rejection_reason
                : null;
        }

        if ($this->protectedInput() !== null || $this->startPayloadProtectionVersion() !== null) {
            return null;
        }

        $payload = $this->payloadData();

        if (! is_array($payload)) {
            return null;
        }

        $reason = $payload['reason'] ?? null;

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    public function commandMessage(): ?string
    {
        $payload = $this->payloadData();

        if (! is_array($payload)) {
            return null;
        }

        $message = $payload['message'] ?? null;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function payloadValues(array $keys): array
    {
        $payload = $this->payloadData();

        if (! is_array($payload)) {
            return [];
        }

        $values = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                $values[$key] = $payload[$key];
            }
        }

        return $values;
    }

    /**
     * @internal
     * @return array{version: int, name: string, intent_key_id: string,
     *     validation_errors: array<string, list<string>>, diagnostics?: array<string, int|string>}|null
     */
    public function protectedSignal(): ?array
    {
        return $this->command_type === CommandType::Signal ? $this->protectedInput() : null;
    }

    /**
     * @internal
     * @return array{version: int, name: string, intent_key_id: string,
     *     validation_errors: array<string, list<string>>, diagnostics?: array<string, int|string>}|null
     */
    public function protectedInput(): ?array
    {
        $key = match ($this->command_type) {
            CommandType::Signal => 'protected_signal',
            CommandType::Update => 'protected_update',
            default => null,
        };
        $metadata = $key === null ? null : ($this->commandContext()[$key] ?? null);
        if ($metadata === null) {
            return null;
        }
        if (! is_array($metadata) || ! is_int($metadata['version'] ?? null)
            || ! is_string($metadata['name'] ?? null) || ! is_string($metadata['intent_key_id'] ?? null)
            || ! is_array($metadata['validation_errors'] ?? null)) {
            throw new PayloadProtectionException('payload_envelope_unsupported');
        }

        return $metadata;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private static function withRequestIdentity(WorkflowInstance $instance, array $attributes): array
    {
        $commandType = $attributes['command_type'] ?? null;
        $keyedType = $commandType;
        if (! $keyedType instanceof CommandType) {
            $keyedType = is_string($commandType) ? CommandType::tryFrom($commandType) : null;
        }
        $usesRequestId = $commandType === CommandType::Redrive
            || $commandType === CommandType::Redrive->value;
        $context = is_array($attributes['context'] ?? null) ? $attributes['context'] : [];
        $serviceCallIdentity = ServiceCallEffectIdentity::fromContext($context);
        if ($serviceCallIdentity instanceof ServiceCallEffectIdentity) {
            $context = $serviceCallIdentity->persistentContext($context);
            $attributes['context'] = $context;
        }

        $bridgeIdentity = BridgeCommandIdentity::fromContext($context);
        if ($bridgeIdentity instanceof BridgeCommandIdentity) {
            $context = $bridgeIdentity->persistentContext($context);
            $attributes['context'] = $context;
            if ($serviceCallIdentity === null && in_array($commandType, [
                CommandType::Signal, CommandType::Signal->value, CommandType::Update, CommandType::Update->value,
            ], true)) {
                $attributes['request_id'] = $bridgeIdentity->storageToken();

                return $attributes;
            }
        }

        if ($serviceCallIdentity instanceof ServiceCallEffectIdentity && in_array($commandType, [
            CommandType::Start, CommandType::Start->value,
            CommandType::Signal, CommandType::Signal->value,
            CommandType::Update, CommandType::Update->value,
        ], true)) {
            $attributes['request_id'] = $serviceCallIdentity->storageToken();
        } elseif ($keyedType instanceof CommandType && CommandRequestIdentity::supports($keyedType)) {
            // Caller keys remain independent of bridge/service-call identities.
            $context['request'] = is_array($context['request'] ?? null) ? $context['request'] : [];
            $context['request']['request_id'] = CommandRequestIdentity::fromContext($context, $keyedType);
            $attributes['context'] = $context;
            $attributes['request_id'] = CommandRequestIdentity::storageToken($instance, $keyedType, $context);
        } elseif ($usesRequestId) {
            $request = is_array($attributes['context']['request'] ?? null)
                ? $attributes['context']['request']
                : [];

            if (is_string($request['request_id'] ?? null) && $request['request_id'] !== '') {
                $attributes['request_id'] ??= $request['request_id'];
            }
        } else {
            unset($attributes['request_id']);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function payloadData(): ?array
    {
        $protectedInput = $this->protectedInput();
        if ($protectedInput !== null) {
            $arguments = [];
            if ($this->payload !== null) {
                $namespace = $this->run()
                    ->value('namespace');
                $namespace = is_string($namespace) ? $namespace : null;
                $codec = $this->payload_codec ?? 'avro';
                $arguments = RunPayloadProtection::inputArguments(
                    $protectedInput['version'],
                    $namespace,
                    $codec,
                    $this->command_type === CommandType::Update ? 'update_input' : 'signal_input',
                    $this->payload,
                );
            } elseif ($this->status !== CommandStatus::Rejected) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            return [
                'name' => $protectedInput['name'],
                'arguments' => $arguments,
                'validation_errors' => $protectedInput['validation_errors'],
                ...($protectedInput['diagnostics'] ?? []),
            ];
        }

        if ($this->payload === null) {
            return null;
        }

        $codec = is_string($this->payload_codec) && $this->payload_codec !== ''
            ? $this->payload_codec
            : null;

        $version = $this->startPayloadProtectionVersion();
        if ($version !== null) {
            $namespace = $this->workflow_run_id === null
                ? $this->instance()
                    ->value('namespace')
                : $this->run()
                    ->value('namespace');
            $namespace = is_string($namespace) ? $namespace : null;
            $blob = ExternalPayloads::resolveStoredPayload($this->payload, $codec, $namespace);
            $payload = RunPayloadProtection::open($version, $namespace, $codec ?? 'avro', 'workflow_input', $blob);

            return is_array($payload) ? $payload : null;
        }

        $namespace = null;

        // Inline bytes do not consult namespace storage policy. Timeline
        // projection can read the same command for thousands of events.
        // Configured models and payload casts retain their original read path.
        $inline = static::class === self::class
            && ! array_key_exists('payload', $this->getCasts())
            && ! ExternalPayloads::isStoredReference($this->payload);
        if (! $inline && $this->workflow_run_id !== null) {
            $namespace = ConfiguredV2Models::query('run_model', WorkflowRun::class)
                ->whereKey($this->workflow_run_id)
                ->value('namespace');
            $namespace = is_string($namespace) ? $namespace : null;
        }

        // Each history event that snapshots this command reads its target
        // name. A child start snapshots its start command twice (#1286).
        $inline = $inline && is_string($this->payload);
        if ($inline && $this->decodedInlinePayload !== null
            && $this->decodedInlinePayload[0] === $this->payload
            && $this->decodedInlinePayload[1] === $codec) {
            return $this->decodedInlinePayload[2];
        }

        $blob = ExternalPayloads::resolveStoredPayload($this->payload, $codec, $namespace);

        $payload = $codec !== null
            ? Serializer::unserializeWithCodec($codec, $blob)
            : Serializer::unserializeWithCodec('avro', $blob);
        $payload = is_array($payload)
            ? $payload
            : null;

        if ($inline) {
            $this->decodedInlinePayload = [$this->payload, $codec, $payload];
        }

        return $payload;
    }

    private function startPayloadProtectionVersion(): ?int
    {
        if ($this->command_type !== CommandType::Start) {
            return null;
        }
        $version = $this->commandContext()['payload_protection_version'] ?? null;

        return $version === null ? null : (int) $version;
    }
}
