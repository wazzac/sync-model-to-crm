<?php

namespace Wazza\SyncModelToCrm\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;

/**
 * Sync a model to the CRM on the queue.
 *
 * The worker loads a fresh copy of the model, so it always syncs the latest data. Hard deleted models
 * can't be queued, because there is nothing left to load.
 */
class SyncModelToCrmJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * How many times the sync itself may fail. Waiting for another job of the same model doesn't count.
     *
     * @var int
     */
    public $maxExceptions = 3;

    /**
     * Drop the job if the model was deleted before the job ran.
     *
     * @var bool
     */
    public $deleteWhenMissingModels = true;

    /**
     * @param Model $model
     * @param array|string|null $actions `null` for a patch (create or update)
     * @param bool $associations
     * @param string|array|null $environment
     * @param string|array|null $provider
     */
    public function __construct(
        public Model $model,
        public array|string|null $actions = null,
        public bool $associations = true,
        public string|array|null $environment = null,
        public string|array|null $provider = null
    ) {
        $this->onConnection(config('sync_modeltocrm.queue.connection'));
        $this->onQueue(config('sync_modeltocrm.queue.queue'));

        // don't let a worker read the model before its transaction is committed
        $this->afterCommit();
    }

    /**
     * Sync one model at a time, otherwise two jobs could both create the CRM record.
     *
     * @return array
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->model->getTable() . ':' . $this->model->getKey()))
                ->releaseAfter(10)
                ->expireAfter(300),
        ];
    }

    /**
     * Seconds to wait before each retry.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    /**
     * Time based, so that jobs released by the overlap lock don't run out of attempts.
     *
     * @return DateTimeInterface
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    /**
     * @return void
     * @throws CrmApiException
     */
    public function handle(): void
    {
        try {
            app(CrmSyncController::class)
                ->setActions($this->actions)
                ->setModel($this->model)
                ->throwOnFailure()
                ->execute($this->associations, $this->environment, $this->provider);
        } catch (CrmApiException $e) {
            // no point in retrying, for example, an invalid property
            if (!$e->isRetryable() && $this->job !== null) {
                $this->fail($e);
                return;
            }
            throw $e;
        }
    }
}
