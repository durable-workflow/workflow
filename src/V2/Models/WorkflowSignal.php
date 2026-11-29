<?php

declare(strict_types=1);

namespace Workflow\V2\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Traits\ResolvesStorageConnection;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\SignalStatus;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\RunPayloadProtection;

class WorkflowSignal extends Model
{
    use ResolvesStorageConnection;

    use HasUlids;

    public $incrementing = false;

    protected $table = 'workflow_signal_records';

    protected $guarded = [];

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $casts = [
        'status' => SignalStatus::class,
        'outcome' => CommandOutcome::class,
        'command_sequence' => 'integer',
        'workflow_sequence' => 'integer',
        'validation_errors' => 'array',
        'received_at' => 'datetime',
        'applied_at' => 'datetime',
        'rejected_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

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

    public function command(): BelongsTo
    {
        return $this->belongsTo(
            ConfiguredV2Models::resolve('command_model', WorkflowCommand::class),
            'workflow_command_id',
        );
    }

    /**
     * @return array<int, mixed>
     */
    public function signalArguments(): array
    {
        $run = $this->relationLoaded('run') ? $this->run : $this->run()
            ->first();
        $version = RunPayloadProtection::version($run);
        if (! is_string($this->arguments) || $this->arguments === '') {
            if ($version !== null && $this->status !== SignalStatus::Rejected) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            return [];
        }

        $namespace = is_string($run?->namespace) ? $run->namespace : null;
        $codec = is_string($this->payload_codec) && $this->payload_codec !== '' ? $this->payload_codec : 'avro';
        if ($version !== null) {
            return RunPayloadProtection::signalArguments($version, $namespace, $codec, $this->arguments);
        }

        $blob = ExternalPayloads::resolveStoredPayload($this->arguments, $codec, $namespace);
        $arguments = RunPayloadProtection::open(null, $namespace, $codec, 'signal_input', $blob);

        return is_array($arguments) ? array_values($arguments) : [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function normalizedValidationErrors(): array
    {
        if (! is_array($this->validation_errors)) {
            return [];
        }

        $normalized = [];

        foreach ($this->validation_errors as $field => $messages) {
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
}
