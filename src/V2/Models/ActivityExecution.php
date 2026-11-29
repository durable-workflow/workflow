<?php

declare(strict_types=1);

namespace Workflow\V2\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Traits\ResolvesStorageConnection;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\RunPayloadProtection;

class ActivityExecution extends Model
{
    use ResolvesStorageConnection;

    use HasUlids;

    public $incrementing = false;

    protected $table = 'activity_executions';

    protected $guarded = [];

    protected $keyType = 'string';

    protected $hidden = ['last_heartbeat_checkpoint'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $casts = [
        'status' => ActivityStatus::class,
        'retry_policy' => 'array',
        'activity_options' => 'array',
        'parallel_group_path' => 'array',
        'started_at' => 'datetime',
        'closed_at' => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'schedule_deadline_at' => 'datetime',
        'close_deadline_at' => 'datetime',
        'schedule_to_close_deadline_at' => 'datetime',
        'heartbeat_deadline_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(ConfiguredV2Models::resolve('run_model', WorkflowRun::class), 'workflow_run_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(
            ConfiguredV2Models::resolve('activity_attempt_model', ActivityAttempt::class),
            'activity_execution_id',
        )
            ->orderBy('attempt_number')
            ->oldest('started_at')
            ->oldest('id');
    }

    /**
     * @return array<int, mixed>
     */
    public function activityArguments(): array
    {
        $run = $this->payloadRun();
        if ($this->arguments === null) {
            if (RunPayloadProtection::version($run) !== null) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            return [];
        }

        /** @var array<int, mixed> $arguments */
        $arguments = $this->openPayload($this->arguments, $run, 'activity_input');

        return $arguments;
    }

    public function activityResult(): mixed
    {
        if ($this->result === null && $this->status !== ActivityStatus::Completed) {
            return null;
        }

        $run = $this->payloadRun();
        if ($this->result === null) {
            if (RunPayloadProtection::version($run) !== null) {
                throw new PayloadProtectionException('payload_protection_required');
            }

            return null;
        }

        return $this->openPayload($this->result, $run, 'activity_result');
    }

    private function payloadRun(): ?WorkflowRun
    {
        if ($this->relationLoaded('run') && $this->run instanceof WorkflowRun) {
            return $this->run;
        }

        return $this->workflow_run_id === null ? null : ConfiguredV2Models::query('run_model', WorkflowRun::class)
            ->find($this->workflow_run_id);
    }

    private function openPayload(string $blob, ?WorkflowRun $run, string $boundary): mixed
    {
        $namespace = is_string($run?->namespace) ? $run->namespace : null;
        $codec = is_string($this->payload_codec) && $this->payload_codec !== '' ? $this->payload_codec : 'avro';
        $blob = ExternalPayloads::resolveStoredPayload($blob, $codec, $namespace);

        return RunPayloadProtection::open(RunPayloadProtection::version($run), $namespace, $codec, $boundary, $blob);
    }
}
