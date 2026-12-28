<?php

namespace App\Jobs;

use App\Services\MailService;
use App\Models\MailLog;
use App\Services\Auth\EmailChallenge;
use App\Services\Auth\LoginTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $params;
    protected ?string $deliveryId = null;

    public $tries = 3;
    public $timeout = 10;
    public $backoff = [15, 60];
    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($params, $queue = 'send_email')
    {
        $this->onQueue($queue);
        $this->params = $params;
        $this->deliveryId = (string) Str::uuid();
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $deliveryId = $this->deliveryId ?? $this->job?->uuid() ?? (string) Str::uuid();
        $attempt = max(1, $this->attempts());
        $challenge = $this->params['challenge'] ?? [];
        if (($this->params['template_name'] ?? null) === 'verify'
            && !EmailChallenge::canDeliver($this->params['email'], $challenge, (string) ($this->params['template_value']['code'] ?? ''))) {
            $this->finishWithoutDelivery($deliveryId, $attempt);
            return;
        }
        if (($this->params['template_name'] ?? null) === 'mailLogin') {
            $legacy = !isset($challenge['ticket']);
            $ticket = $challenge['ticket'] ?? null;
            if ($legacy) {
                // Previous releases stored the ticket inside the login link.
                $fragment = parse_url((string) ($this->params['template_value']['link'] ?? ''), PHP_URL_FRAGMENT);
                parse_str(explode('?', (string) $fragment, 2)[1] ?? '', $query);
                $ticket = $query['verify'] ?? null;
            }
            if (!is_string($ticket) || !LoginTicket::canDeliver($ticket, $legacy)) {
                $this->finishWithoutDelivery($deliveryId, $attempt);
                return;
            }
        }
        $mailLog = MailService::sendEmail($this->params + [
            'delivery_id' => $deliveryId, 'attempt' => $attempt, 'max_attempts' => $this->tries,
        ]);
        if ($mailLog['error']) {
            if (!($mailLog['retryable'] ?? true) || $this->attempts() >= $this->tries) {
                $this->fail(new \RuntimeException($mailLog['error']));
                return;
            }
            $this->release($this->backoff[min(max($this->attempts() - 1, 0), count($this->backoff) - 1)]);
        }
    }

    public function failed(?\Throwable $exception = null): void
    {
        if ($this->deliveryId !== null) {
            $this->markLastFailureFinal($this->deliveryId);
        }
    }

    private function finishWithoutDelivery(string $deliveryId, int $attempt): void
    {
        $this->markLastFailureFinal($deliveryId);
        Log::info('Expired or superseded authentication mail skipped', ['delivery_id' => $deliveryId, 'attempt' => $attempt]);
    }

    private function markLastFailureFinal(string $deliveryId): void
    {
        try {
            $last = MailLog::where('delivery_id', $deliveryId)->orderByDesc('id')->first();
            if ($last && $last->error !== null && !$last->is_final) {
                $last->update(['is_final' => true]);
            }
        } catch (\Throwable $error) {
            Log::warning('Mail final status write failed', ['exception' => $error::class]);
        }
    }
}
