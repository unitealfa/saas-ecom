<?php

use App\Enums\Central\Billing\DeliveryStatusEnum;
use App\Services\Central\Billing\SaasDocumentDeliveryService;
use App\Services\Central\Billing\SaasInvoiceIssuanceService;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

require_once dirname(__DIR__, 2).'/Support/ManualBillingFixtures.php';

pest()->extend(TestCase::class);

test('a Redis worker builds and delivers one document to the isolated in-memory transport', function (): void {
    if (getenv('AYDRA_TEST_REDIS_PORT') !== '16379') {
        $this->markTestSkipped('Requires the isolated Redis test instance.');
    }
    if (! app()->environment('testing')
        || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost', '::1'], true)
        || config('database.connections.mysql.url') || ! preg_match('/^aydra_test_[a-f0-9]{12}_/', DB::connection()->getDatabaseName())
        || DB::transactionLevel() !== 0) {
        throw new LogicException('Document delivery requires an isolated test database and Redis.');
    }

    $this->useIsolatedRedis();
    // Exercise the configured mailer name required by the delivery service, but
    // replace its transport for this test only. No SMTP connection is made.
    config([
        'queue.default' => 'redis', 'queue.documents_connection' => 'redis',
        'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array'],
        'mail.from.address' => 'aydra-test@example.com',
    ]);
    Mail::purge('smtp');
    $transport = Mail::mailer('smtp')->getSymfonyTransport();
    if (config('database.redis.queues.host') !== '127.0.0.1'
        || (int) config('database.redis.queues.port') !== 16379
        || ! $transport instanceof ArrayTransport) {
        throw new LogicException('Redis or mail transport is not isolated.');
    }

    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $recipient = 'aydra-'.Str::uuid().'@example.com';
    $fixture = manualPaymentFixture(issued: false, recipient: $recipient);
    $invoice = app(SaasInvoiceIssuanceService::class)->issue($fixture['actor'], $fixture['invoice'], $fixture['invoice']->managementState());
    $invoice->load('media');
    $before = $invoice->getAttributes();
    $pdf = Storage::disk($invoice->media->disk)->get($invoice->media->storage_key);
    $queue = Queue::connection('redis');
    expect($queue->size('saas-documents'))->toBe(0)
        ->and($transport->messages())->toHaveCount(0);

    $delivery = app(SaasDocumentDeliveryService::class)->request($fixture['actor'], $invoice->uuid);
    expect(DB::transactionLevel())->toBe(0)
        ->and($delivery->refresh()->delivery_status)->toBe(DeliveryStatusEnum::PENDING)
        ->and($delivery->attempts_count)->toBe(0)
        ->and($queue->size('saas-documents'))->toBe(1);

    $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'saas-documents', '--once' => true,
        '--sleep' => 0, '--tries' => 1, '--timeout' => 60, '--no-interaction' => true])->assertExitCode(0);
    expect($delivery->refresh()->delivery_status)->toBe(DeliveryStatusEnum::SENT)
        ->and($delivery->attempts_count)->toBe(1)->and($delivery->sent_at)->not->toBeNull()
        ->and($queue->size('saas-documents'))->toBe(0)->and($invoice->fresh()->getAttributes())->toBe($before);

    expect($transport->messages())->toHaveCount(1);
    $sent = $transport->messages()->first();
    $message = $sent->getOriginalMessage();
    expect($message)->toBeInstanceOf(Email::class);
    expect(array_map(fn ($address) => $address->getAddress(), $sent->getEnvelope()->getRecipients()))->toBe([$recipient]);
    expect(array_map(fn ($address) => $address->getAddress(), $message->getTo()))->toBe([$recipient])
        ->and($message->getAttachments())->toHaveCount(1);
    $attachment = $message->getAttachments()[0];
    expect($attachment->getMediaType().'/'.$attachment->getMediaSubtype())->toBe('application/pdf');
    expect(hash('sha256', $attachment->getBody()))->toBe(hash('sha256', $pdf));

    app(SaasDocumentDeliveryService::class)->request($fixture['actor'], $invoice->uuid);
    expect($queue->size('saas-documents'))->toBe(0)
        ->and($delivery->fresh()->attempts_count)->toBe(1)
        ->and($transport->messages())->toHaveCount(1);
});
