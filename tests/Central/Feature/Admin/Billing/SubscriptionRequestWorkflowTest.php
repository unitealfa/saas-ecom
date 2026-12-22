<?php

use App\Enums\Central\Billing\DocumentStatusEnum;
use App\Enums\Central\Billing\TransferStatusEnum;
use App\Enums\Central\Billing\TriggerEventEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Enums\Central\Subscriptions\PaymentChoiceEnum;
use App\Enums\Central\Subscriptions\RequestStatusEnum;
use App\Enums\Central\Subscriptions\StatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Billing\SaasCreditNote;
use App\Models\Central\Billing\SaasPayment;
use App\Models\Central\Features\Feature;
use App\Models\Central\Media\Media;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Roles\Role;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Subscriptions\SubscriptionRequest;
use App\Models\User;
use App\Notifications\Central\Subscriptions\SubscriptionWorkflowNotification;
use App\Services\Central\Billing\BillingRuleService;
use App\Services\Central\Billing\PaymentDocumentService;
use App\Services\Central\Billing\SaasCreditNoteService;
use App\Services\Central\Billing\SaasInvoiceIssuanceService;
use App\Services\Central\Billing\SaasPaymentService;
use App\Services\Central\Media\PrivateMediaAccessService;
use App\Services\Central\Plans\PublicPlanCatalog;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Central\Subscriptions\SubscriptionRequestPaymentState;
use App\Services\Central\Subscriptions\SubscriptionRequestService;
use App\Services\Central\Subscriptions\SubscriptionWorkflowNotifier;
use Database\Factories\Central\MediaFactory;
use Database\Seeders\Central\FreePlanSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 4).'/Support/ManualBillingFixtures.php';

function requestFixture(): array
{
    $f = manualPaymentFixture(issued: false);
    $f['subscription']->forceFill(['status' => StatusEnum::CANCELLED])->save();
    $f['plan'] = Plan::factory()->create(['name' => 'Pro fictif', 'is_active' => true, 'monthly_price' => '3000.00', 'annual_price' => '36000.00']);

    return $f;
}

function subscriptionRequestInput(array $f): array
{
    return ['plan_uuid' => $f['plan']->uuid, 'period' => 1, 'expected_amount' => '3000.00',
        'payment_choice' => PaymentChoiceEnum::CASH->value, 'operation_id' => (string) Str::uuid()];
}

function requestWithInitialProof(array $f): SubscriptionRequest
{
    $payment = manualExternalPayload();
    unset($payment['operation_id'], $payment['currency']);

    return app(SubscriptionRequestService::class)->create($f['owner'], [
        ...subscriptionRequestInput($f), 'payment_choice' => PaymentChoiceEnum::EXTERNAL->value, 'payment' => $payment,
    ], UploadedFile::fake()->image('initial-proof.png'));
}

function issueHistoricalRequest(array $f, SubscriptionRequest $request): SubscriptionRequest
{
    app(SaasInvoiceIssuanceService::class)->issue($f['actor'], $request->invoice, $request->invoice->managementState());

    return $request->refresh();
}

test('a submitted subscription request appears for an authorized administrator', function (string $amount): void {
    Notification::fake();
    $f = requestFixture();
    $f['plan']->forceFill(['monthly_price' => $amount])->save();
    $payload = [...subscriptionRequestInput($f), 'expected_amount' => $amount];
    if ($amount === '0.00') {
        unset($payload['payment_choice']);
    }

    $this->actingAs($f['owner'], 'central')->get(route('owner.subscriptions.index'))->assertOk();
    expect(SubscriptionRequest::where('user_id', $f['owner']->id)->count())->toBe(0);
    $this->post(route('owner.subscriptions.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
    $request = SubscriptionRequest::where('user_id', $f['owner']->id)->sole();
    Notification::assertSentTo(App\Models\Central\Users\User::findOrFail($f['actor']->id), SubscriptionWorkflowNotification::class,
        fn (SubscriptionWorkflowNotification $notice): bool => $notice->event === SubscriptionRequestService::CREATED);
    $this->actingAs($f['actor'], 'central')->get(route('central.subscription-requests.index'))
        ->assertOk()->assertSee($request->uuid)
        ->assertViewHas('requests', fn ($requests): bool => $requests->getCollection()->contains('id', $request->id));
    $this->get(route('central.subscription-requests.show', $request))->assertOk()->assertSee($request->uuid);
})->with(['free' => '0.00', 'paid' => '3000.00']);

test('a zero price offer requires administrative approval and issues a zero invoice without a payment', function (): void {
    Notification::fake();
    $fixture = requestFixture();
    $fixture['plan']->forceFill(['monthly_price' => '0.00', 'annual_price' => '0.00'])->save();
    $payload = subscriptionRequestInput($fixture);
    $payload['expected_amount'] = '0.00';
    unset($payload['payment_choice']);

    $this->actingAs($fixture['owner'], 'central')->post(route('owner.subscriptions.store'), $payload)
        ->assertSessionHasNoErrors()->assertRedirect();
    $request = SubscriptionRequest::where('user_id', $fixture['owner']->id)->sole();
    expect($request->payment_choice)->toBe(PaymentChoiceEnum::CASH)
        ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED)
        ->and($request->statusLabel())->toBe('En attente de validation');

    $approval = route('central.subscription-requests.accept', $request);
    $decision = ['expected_state' => $request->managementState(), 'decision_confirmed' => '1'];
    $this->post($approval, $decision)->assertForbidden();
    $this->actingAs($fixture['actor'], 'central')->get(route('central.subscription-requests.index'))
        ->assertOk()->assertSee('Accepter la demande')->assertSee('Refuser')
        ->assertSee('name="decision_confirmed"', false);
    $this->post($approval, ['expected_state' => $request->managementState()])->assertSessionHasErrors('decision_confirmed');
    expect($request->refresh()->status)->not->toBe(RequestStatusEnum::ACCEPTED);
    $this->actingAs($fixture['actor'], 'central')->post($approval, $decision)
        ->assertSessionHasNoErrors()->assertRedirect();
    $request->refresh();
    $invoice = $request->invoice;

    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->subscription->status)->toBe(StatusEnum::ACTIVE)
        ->and($invoice->status)->toBe(DocumentStatusEnum::ISSUED)
        ->and($invoice->total_amount)->toBe('0.00')
        ->and($invoice->tax_amount)->toBe('0.00')
        ->and($invoice->billing_rule_snapshot['approval_actor_name'])->toBe($fixture['actor']->name)
        ->and($invoice->payments()->exists())->toBeFalse()
        ->and($invoice->document_media_id)->not->toBeNull();
});

test('the owner confirms the comparison before immediately returning to the designated default', function (): void {
    $fixture = requestFixture();
    $this->seed(FreePlanSeeder::class);
    $default = Plan::where('code', 'free')->sole();
    $default->forceFill(['is_default' => true])->save();
    $source = Subscription::factory()->create(['user_id' => $fixture['owner']->id,
        'plan_id' => $fixture['plan']->id, 'status' => StatusEnum::ACTIVE, 'agreed_amount' => '3000.00',
        'period_starts_at' => now()->subDay(), 'period_ends_at' => now()->addMonth()]);
    $url = route('owner.subscriptions.switch-to-default', $source);
    $payload = ['expected_state' => $source->transitionState(), 'plan_uuid' => $default->uuid,
        'expected_plan_state' => $default->compositionState($default->features)];

    $this->actingAs($fixture['owner'], 'central')->get(route('owner.subscriptions.index'))
        ->assertOk()->assertSee('Passer au plan par défaut')->assertSee($source->plan->name);
    $this->post($url, $payload)->assertSessionHasErrors('confirmed');
    $this->post($url, [...$payload, 'confirmed' => '1'])->assertRedirect()->assertSessionHasNoErrors();

    $current = Subscription::where('user_id', $fixture['owner']->id)->where('status', StatusEnum::ACTIVE)->sole();
    expect($source->refresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($current->plan_id)->toBe($default->id)
        ->and($current->period_ends_at)->toBeNull();
});

test('returning to the default plan preserves a scheduled period', function (): void {
    $fixture = requestFixture();
    $this->seed(FreePlanSeeder::class);
    $default = Plan::where('code', 'free')->sole();
    $default->forceFill(['is_default' => true])->save();
    $source = Subscription::factory()->create(['user_id' => $fixture['owner']->id,
        'plan_id' => $fixture['plan']->id, 'status' => StatusEnum::ACTIVE, 'agreed_amount' => '3000.00',
        'period_starts_at' => now()->subDay(), 'period_ends_at' => now()->addMonth()]);
    $scheduled = Subscription::factory()->create(['user_id' => $fixture['owner']->id,
        'status' => StatusEnum::SCHEDULED, 'period_starts_at' => now()->addMonth(), 'period_ends_at' => now()->addMonths(2)]);
    $this->actingAs($fixture['owner'], 'central')->post(route('owner.subscriptions.switch-to-default', $source), [
        'expected_state' => $source->transitionState(), 'plan_uuid' => $default->uuid,
        'expected_plan_state' => $default->compositionState($default->features), 'confirmed' => '1',
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($source->fresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($scheduled->fresh()->status)->toBe(StatusEnum::SCHEDULED)
        ->and(Subscription::where('user_id', $fixture['owner']->id)->where('status', StatusEnum::ACTIVE)->sole()->plan_id)->toBe($default->id);
});

test('invoice and receipt open as protected printable PDFs without changing normal downloads', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '3000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]);
    $invoiceUrl = URL::temporarySignedRoute('owner.invoices.download', now()->addMinutes(5), ['invoice' => $request->invoice, 'inline' => 1]);
    $response = $this->actingAs($f['owner'], 'central')->get($invoiceUrl)->assertOk()
        ->assertHeader('content-type', 'application/pdf')->assertHeader('x-content-type-options', 'nosniff')
        ->assertStreamedContent(Storage::disk('local')->get($request->invoice->media->storage_key));
    expect($response->headers->get('content-disposition'))->toStartWith('inline;');
    $download = URL::temporarySignedRoute('owner.invoices.download', now()->addMinutes(5), ['invoice' => $request->invoice]);
    expect($this->get($download)->assertOk()->headers->get('content-disposition'))->toStartWith('attachment;');
    $this->get($download.'&inline=1')->assertForbidden();

    foreach (['owner' => $f['owner'], 'central' => $f['actor']] as $prefix => $actor) {
        $url = URL::temporarySignedRoute($prefix.'.payments.receipt', now()->addMinutes(5), ['payment' => $request->payment, 'inline' => 1]);
        $response = $this->actingAs($actor, 'central')->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        expect($response->headers->get('content-disposition'))->toStartWith('inline;');
    }
    $this->actingAs(User::factory()->create(), 'central')->get($invoiceUrl)->assertForbidden();
    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)->and(SaasPayment::count())->toBe(1);
});

test('T01 T02 a request has only an internal draft before confirmed payment', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    expect($request)->toBeInstanceOf(SubscriptionRequest::class)
        ->and($request->user_id)->toBe($f['owner']->id)
        ->and($request->status)->toBe(RequestStatusEnum::AWAITING_PAYMENT)
        ->and($request->subscription->agreed_amount)->toBe('3000.00')
        ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED)
        ->and($request->invoice->status)->toBe(DocumentStatusEnum::DRAFT)
        ->and($request->invoice->total_amount)->toBe('3000.00')
        ->and($request->invoice->media)->toBeNull()->and($request->invoice->number)->toBeNull()
        ->and(SaasPayment::count())->toBe(0);
});

test('an unavailable invoice reports its validation reason during approval', function (): void {
    $fixture = requestFixture();
    config(['central.billing.request_rule_code' => 'missing-rule']);
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($fixture['owner'], subscriptionRequestInput($fixture));
    $message = 'Une seule règle de facture applicable doit être sélectionnée côté serveur.';

    expect($request->invoice)->toBeNull()->and($request->invoice_error)->toBe($message);
    try {
        $service->accept($fixture['actor'], $request, $request->managementState(), []);
        $this->fail('L’approbation devait refuser une facture indisponible.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['request'])->toContain($message);
    }
    expect($request->refresh()->invoice)->toBeNull()
        ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED);
});

test('missing fiscal configuration preserves the request and a retry issues only one invoice', function (): void {
    $f = requestFixture();
    $issuer = config('central.billing.issuer');
    config(['central.billing.issuer.name' => []]);
    $input = subscriptionRequestInput($f);
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], $input);
    expect($request->status)->toBe(RequestStatusEnum::INVOICE_PENDING)->and($request->invoice)->toBeNull()
        ->and($request->getAttribute('invoice_error'))->not->toBeNull()->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED);
    config(['central.billing.issuer' => $issuer]);
    $request = $service->prepareInvoice($f['owner'], $request, $request->managementState());
    $replay = $service->create($f['owner'], $input);
    expect($request->status)->toBe(RequestStatusEnum::AWAITING_PAYMENT)->and($replay->id)->toBe($request->id)
        ->and($replay->current_invoice_id)->toBe($request->current_invoice_id)->and($request->periods()->count())->toBe(1);
});

test('the request invoice authorization never grants a customer administrative invoice rights', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    expect(Gate::forUser($f['owner'])->allows('issue', $request->invoice))->toBeFalse()
        ->and(Gate::forUser($f['owner'])->allows('view', $request->invoice))->toBeFalse();
    $this->actingAs($f['owner'], 'central')->post('/admin/billing/invoices/'.$request->invoice->uuid.'/issue', ['expected_state' => $request->invoice->managementState()])->assertNotFound();
    $this->get(route('owner.invoices.show', $request->invoice))->assertOk()->assertSee($request->invoice->number);
});

test('T08 T10 cash acceptance confirms the full payment and request together without bank details', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '3000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]);
    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->payment->getAttribute('transfer_status'))->toBe(TransferStatusEnum::VERIFIED)
        ->and($request->subscription->status)->toBe(StatusEnum::ACTIVE)
        ->and($request->payment->documents()->where('collection_name', PaymentDocumentService::RECEIPT)->exists())->toBeTrue();
});

test('T11 T23 an external refusal preserves the old proof and allows a new declaration', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = requestWithInitialProof($f);
    $proof = fn () => UploadedFile::fake()->image('preuve.png');
    $request = $service->submitProof($f['owner'], $request, $request->managementState(), manualExternalPayload(), $proof());
    $previous = $request->payment;
    expect($request->status)->toBe(RequestStatusEnum::REVIEW)->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED);
    $request = $service->reject($f['actor'], $request, $request->managementState(), 'Justificatif non confirmé', $previous->managementState());
    expect($request->status)->toBe(RequestStatusEnum::REJECTED)->and($previous->refresh()->getAttribute('transfer_status'))->toBe(TransferStatusEnum::REJECTED);
    $request = requestWithInitialProof($f);
    expect($request->status)->toBe(RequestStatusEnum::REVIEW)->and($request->current_payment_id)->not->toBe($previous->getKey())
        ->and($previous->documents()->exists())->toBeTrue()->and($request->getAttribute('decision_reason'))->toBeNull();
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        ...manualVerification($request->payment), 'expected_payment_state' => $request->payment->managementState(),
    ]);
    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)->and($request->subscription->status)->toBe(StatusEnum::ACTIVE);
});

test('T36 refusal requires a reason and a stale decision cannot change the request', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $expected = $request->managementState();
    expect(fn () => $service->reject($f['actor'], $request, $expected, ''))->toThrow(ValidationException::class);
    $request = $service->reject($f['actor'], $request, $expected, 'Demande à corriger');
    expect(fn () => $service->accept($f['actor'], $request, $expected, []))->toThrow(AuthorizationException::class);
    expect($request->refresh()->status)->toBe(RequestStatusEnum::REJECTED)->and(SaasPayment::count())->toBe(0);
});

test('T20 T21 T22 changing the payment method or proof invalidates the previous decision', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $invoice = $request->current_invoice_id;
    $payment = ['method' => 3, 'amount' => '3000.00'];
    $request = $service->changePaymentChoice($f['owner'], $request, $request->managementState(), PaymentChoiceEnum::EXTERNAL,
        ['payment' => $payment], UploadedFile::fake()->image('initial.png'));
    $request = $service->submitProof($f['owner'], $request, $request->managementState(), manualExternalPayload(), UploadedFile::fake()->image('avant.png'));
    $oldPayment = $request->payment;
    $oldState = $request->managementState();
    $request = $service->submitProof($f['owner'], $request, $oldState, manualExternalPayload(), UploadedFile::fake()->image('apres.png'));
    expect($request->current_payment_id)->not->toBe($oldPayment->getKey())
        ->and($oldPayment->refresh()->getAttribute('transfer_status'))->toBe(TransferStatusEnum::CANCELLED)
        ->and($oldPayment->documents()->exists())->toBeTrue();
    expect(fn () => $service->accept($f['actor'], $request, $oldState, manualVerification($oldPayment)))->toThrow(ValidationException::class);
    $request = $service->changePaymentChoice($f['owner'], $request, $request->managementState(), PaymentChoiceEnum::CASH);
    expect($request->current_payment_id)->toBeNull()->and($request->current_invoice_id)->toBe($invoice)
        ->and($request->status)->toBe(RequestStatusEnum::AWAITING_PAYMENT);
});

test('the owner and administrative request pages are connected and isolated', function (): void {
    $f = requestFixture();
    $this->actingAs($f['owner'], 'central')->post(route('owner.subscriptions.store'), subscriptionRequestInput($f))->assertSessionHasNoErrors()->assertRedirect();
    $request = SubscriptionRequest::sole();
    expect($request->invoice->status)->toBe(DocumentStatusEnum::DRAFT)->and($request->invoice->number)->toBeNull();
    $this->get(route('owner.subscription-requests.index'))->assertOk()->assertSee('Mes demandes d’abonnement');
    $this->get('http://localhost/demandes-abonnement')->assertOk()->assertSee('Mes demandes d’abonnement');
    $this->get(route('owner.subscription-requests.show', $request))->assertOk()
        ->assertSee('Modifier ou annuler ma demande')->assertSee('Envoyer les modifications');
    $this->get(route('central.subscription-requests.index'))->assertForbidden();
    $this->post(route('central.subscription-requests.accept', $request), [])->assertForbidden();
    $this->actingAs($f['actor'], 'central')->get(route('central.subscription-requests.index'))->assertOk()->assertSee('Demandes');
    $this->get(route('central.subscription-requests.show', $request))->assertOk()
        ->assertSee('Accepter la demande')->assertSee('montant intégral')
        ->assertSee('name="decision_confirmed"', false);
    $this->post(route('central.subscription-requests.accept', $request), [
        'expected_state' => $request->managementState(), 'decision_confirmed' => '1',
    ])->assertSessionHasNoErrors()->assertRedirect(route('central.subscription-requests.show', $request));
    expect($request->refresh()->status)->toBe(RequestStatusEnum::ACCEPTED);
    $this->actingAs($f['owner'], 'central')->get(route('owner.subscription-requests.show', $request))->assertOk()->assertDontSee('Modifier ou annuler ma demande')->assertSee('Ouvrir le reçu');
});

test('T18 T26 an issued invoice blocks price changes or cancellation until manual correction', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = issueHistoricalRequest($f, $request);
    $other = Plan::factory()->create(['monthly_price' => '5000.00', 'is_active' => true]);
    expect(fn () => $service->revise($f['owner'], $request, $request->managementState(), [
        ...subscriptionRequestInput($f), 'plan_uuid' => $other->uuid, 'expected_amount' => '5000.00',
    ]))->toThrow(ValidationException::class);
    expect(fn () => $service->cancel($f['owner'], $request, $request->managementState()))->toThrow(ValidationException::class);
    expect($request->refresh()->invoice->total_amount)->toBe('3000.00')
        ->and(SaasCreditNote::count())->toBe(0)
        ->and($request->periods()->count())->toBe(1);
});

test('T18 T19 a manually issued full correction permits a new invoice without rewriting the old one', function (bool $changePlan): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = issueHistoricalRequest($f, $request);
    $original = $request->invoice;
    $originalBytes = Storage::disk('local')->get($original->media->storage_key);
    $rules = app(BillingRuleService::class);
    $rule = $rules->create($f['actor'], ['code' => 'request.correction', 'trigger_event' => TriggerEventEnum::INVOICE_CORRECTION->value,
        'parameters' => ['document_type' => 2, 'payment_due_days' => 0]], (string) Str::uuid());
    $rules->validateRule($f['actor'], $rule, $rule->managementState(), 'TEST-CORRECTION');
    $rule->refresh();
    $rules->activate($f['actor'], $rule, $rule->managementState(), now()->subDay()->toDateTimeString(), null);
    $credit = app(SaasCreditNoteService::class)->createCreditNoteDraft($f['actor'], $original, [
        'billing_rule_uuid' => $rule->uuid, 'operation_id' => (string) Str::uuid(), 'expected_state' => $original->managementState(),
        'reason' => 'Correction documentaire manuelle avant changement de période', 'lines' => [[
            'original_line_uuid' => $original->lines()->sole()->uuid, 'quantity' => '1.00', 'total_amount' => '3000.00', 'reason' => 'Correction intégrale autorisée',
        ]],
    ]);
    app(SaasInvoiceIssuanceService::class)->issue($f['actor'], $credit, $credit->managementState());
    $plan = $changePlan ? Plan::factory()->create(['monthly_price' => '5000.00', 'is_active' => true]) : $f['plan'];
    $amount = $changePlan ? '5000.00' : '36000.00';
    $request = $service->revise($f['owner'], $request, $request->managementState(), [
        ...subscriptionRequestInput($f), 'plan_uuid' => $plan->uuid, 'period' => $changePlan ? 1 : 2, 'expected_amount' => $amount,
    ]);
    expect($request->invoice->total_amount)->toBe($amount)->and($request->current_invoice_id)->not->toBe($original->id)
        ->and($request->periods()->count())->toBe(2)->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED)
        ->and($original->refresh()->status)->toBe(DocumentStatusEnum::ISSUED)
        ->and(Storage::disk('local')->get($original->media->storage_key))->toBe($originalBytes);
    expect(fn () => app(SaasPaymentService::class)->recordCashPayment($f['actor'], $original, [
        'amount' => '3000.00', 'currency' => 'DZD', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
        'expected_request_state' => $request->managementState(),
    ]))->toThrow(ValidationException::class);
})->with(['plan' => [true], 'period' => [false]]);

test('T16 an invalid replacement proof does not discard the current valid declaration', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = requestWithInitialProof($f);
    $request = $service->submitProof($f['owner'], $request, $request->managementState(), manualExternalPayload(), UploadedFile::fake()->image('valide.png'));
    $paymentId = $request->current_payment_id;
    expect(fn () => $service->submitProof($f['owner'], $request, $request->managementState(), manualExternalPayload(),
        UploadedFile::fake()->createWithContent('invalide.pdf', '%PDF-1.4 sans fin valide')))->toThrow(ValidationException::class);
    expect($request->refresh()->current_payment_id)->toBe($paymentId)
        ->and($request->payment->getAttribute('transfer_status'))->toBe(TransferStatusEnum::DECLARED);
});

test('T03 T05 private request invoice downloads reject foreign owners and unsigned URLs', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $request = issueHistoricalRequest($f, $request);
    $url = URL::temporarySignedRoute('owner.invoices.download', now()->addMinutes(5), ['invoice' => $request->invoice]);
    $this->actingAs($f['owner'], 'central')->get($url)->assertOk()
        ->assertStreamedContent(Storage::disk('local')->get($request->invoice->media->storage_key));
    $this->get(route('owner.invoices.download', $request->invoice))->assertForbidden();
    $this->actingAs(User::factory()->create(), 'central')->get($url)->assertForbidden();
    $this->get(route('owner.subscription-requests.show', $request))->assertForbidden();
});

test('T37 administrative request actions require their server permissions', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $this->actingAs(User::factory()->create(), 'central');
    $this->get(route('central.subscription-requests.index'))->assertForbidden();
    $this->get(route('central.subscription-requests.show', $request))->assertForbidden();
    foreach (['accept', 'reject'] as $action) {
        $this->post(route('central.subscription-requests.'.$action, $request), [])->assertForbidden();
    }
    expect($request->refresh()->status)->toBe(RequestStatusEnum::AWAITING_PAYMENT)->and(SaasPayment::count())->toBe(0);
});

test('T26 an unissued request can be cancelled without losing its reservation history', function (): void {
    $f = requestFixture();
    config(['central.billing.issuer.name' => []]);
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->cancel($f['owner'], $request, $request->managementState());
    expect($request->status)->toBe(RequestStatusEnum::CANCELLED)->and($request->invoice)->toBeNull()
        ->and($request->subscription->status)->toBe(StatusEnum::CANCELLED)->and($request->periods()->count())->toBe(1)
        ->and(SaasPayment::count())->toBe(0);
});

test('T15 a wrong declared amount without received funds remains correctable and its anomaly is retained', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = requestWithInitialProof($f);
    $request = $service->submitProof($f['owner'], $request, $request->managementState(), manualExternalPayload('2000.00'), UploadedFile::fake()->image('montant-incorrect.png'));
    $previous = $request->payment;
    expect($previous->getAttribute('transfer_status'))->toBe(TransferStatusEnum::UNCERTAIN)->and($previous->hasReportedFunds())->toBeFalse();
    $request = $service->reject($f['actor'], $request, $request->managementState(), 'Montant déclaré incorrect', $previous->managementState());
    $request = requestWithInitialProof($f);
    expect($request->status)->toBe(RequestStatusEnum::REVIEW)->and($request->current_payment_id)->not->toBe($previous->getKey())
        ->and($previous->refresh()->getAttribute('transfer_status'))->toBe(TransferStatusEnum::UNCERTAIN)
        ->and($previous->documents()->exists())->toBeTrue()->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED);
});

test('T09 insufficient cash is retained and cannot be erased by a merchant correction or refusal', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '2000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]);
    expect($request->status)->toBe(RequestStatusEnum::REVIEW)->and($request->payment->hasReportedFunds())->toBeTrue()
        ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED);
    expect(Gate::forUser($f['owner'])->allows('update', $request))->toBeFalse()
        ->and(Gate::forUser($f['actor'])->allows('reject', $request))->toBeFalse();
    expect(fn () => $service->changePaymentChoice($f['owner'], $request, $request->managementState(), PaymentChoiceEnum::EXTERNAL,
        ['payment' => ['method' => 3, 'amount' => '3000.00']], UploadedFile::fake()->image('proof.png')))
        ->toThrow(AuthorizationException::class);
    expect($request->payment->documents()->where('collection_name', PaymentDocumentService::RECEIPT)->count())->toBe(0);
});

test('T46 T47 T48 no commercial refund endpoint or action is available', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $routes = collect(Route::getRoutes()->getRoutes());
    expect($routes->contains(fn ($route): bool => preg_match('/refund|rembours/i', $route->uri().' '.$route->getActionName()) === 1))->toBeFalse();
    $this->actingAs($f['actor'], 'central')->get(route('central.subscription-requests.show', $request))->assertOk()->assertDontSee('Rembourser');
    $this->post('/admin/billing/payments/'.$request->uuid.'/refund')->assertNotFound();
    expect(SaasPayment::withoutGlobalScope('payment')->where('record_type', 2)->count())->toBe(0);
});

test('T43 receipt failure preserves confirmed funds and resumes documents before activating rights', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $documents = Mockery::mock(PaymentDocumentService::class, [app(PrivateMediaAccessService::class), app(SubscriptionWorkflowNotifier::class)])->makePartial();
    $documents->shouldReceive('generatePaymentReceipt')->once()->andThrow(ValidationException::withMessages(['proof' => 'Stockage fictivement indisponible']));
    $this->app->instance(PaymentDocumentService::class, $documents);
    $this->app->forgetInstance(SaasPaymentService::class);
    expect(fn () => app(SubscriptionRequestService::class)->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '3000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]))->toThrow(ValidationException::class);
    $request->refresh();
    expect($request->status)->toBe(RequestStatusEnum::REVIEW)
        ->and($request->payment->getAttribute('transfer_status'))->toBe(TransferStatusEnum::VERIFIED)
        ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED)
        ->and($request->payment->documents()->where('collection_name', PaymentDocumentService::RECEIPT)->count())->toBe(0);
    $this->seed(FreePlanSeeder::class);
    app(DefaultSubscription::class)->ensure($f['owner']);
    expect($request->subscription->refresh()->status)->toBe(StatusEnum::SCHEDULED);
    $this->app->forgetInstance(PaymentDocumentService::class);
    app(SaasPaymentService::class)->resumeCashPayment($f['actor'], $request->payment, $request->payment->managementState());
    expect($request->refresh()->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->subscription->status)->toBe(StatusEnum::ACTIVE)->and(SaasPayment::count())->toBe(1);
    expect(fn () => DB::table('subscription_requests')->where('id', $request->id)->update(['payment_choice' => PaymentChoiceEnum::EXTERNAL->value]))->toThrow(QueryException::class);
});

test('T42 acceptance rollback preserves verified funds but never grants rights without the decision', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = requestWithInitialProof($f);
    $request = $service->submitProof($f['owner'], $request, $request->managementState(), manualExternalPayload(), UploadedFile::fake()->image('rollback.png'));
    $dispatcher = Activity::getEventDispatcher();
    $event = 'eloquent.created: '.Activity::class;
    $listeners = $dispatcher->getRawListeners()[$event] ?? [];
    Activity::created(function (Activity $activity): void {
        if ($activity->getAttribute('event') === SubscriptionRequestPaymentState::ACCEPTED) {
            DB::statement("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Isolated rollback test'");
        }
    });
    try {
        expect(fn () => $service->accept($f['actor'], $request, $request->managementState(), [
            ...manualVerification($request->payment), 'expected_payment_state' => $request->payment->managementState(),
        ]))->toThrow(QueryException::class);
    } finally {
        $dispatcher->forget($event);
        foreach ($listeners as $listener) {
            $dispatcher->listen($event, $listener);
        }
    }
    expect($request->refresh()->status)->toBe(RequestStatusEnum::REVIEW)
        ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED)
        ->and($request->payment->getAttribute('transfer_status'))->toBe(TransferStatusEnum::VERIFIED)
        ->and(Activity::where('event', SubscriptionRequestPaymentState::ACCEPTED)->count())->toBe(0);
});

test('public plan feature presentation is cached and invalidated after committed edits', function (): void {
    config(['central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.backend' => 'file', 'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => false]);
    $f = requestFixture();
    $feature = Feature::factory()->create(['name' => 'Boutiques fictives', 'is_active' => true,
        'value_type' => ValueTypeEnum::QUANTITY]);
    $link = PlanFeature::create(['plan_id' => $f['plan']->id, 'feature_id' => $feature->id, 'is_active' => true, 'limit' => 3]);
    $catalog = app(PublicPlanCatalog::class);
    DB::commit();
    try {
        $catalog->invalidate();
        DB::enableQueryLog();
        $first = $catalog->available();
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
        DB::flushQueryLog();
        expect($catalog->available())->toBe($first)->and(DB::getQueryLog())->toBe([]);
        DB::disableQueryLog();
        expect(collect($first)->firstWhere('uuid', $f['plan']->uuid)['features'])->toBe([['name' => 'Boutiques fictives', 'value' => '3']]);
        $link->update(['limit' => 4]);
        $feature->update(['name' => 'Boutiques corrigées']);
        expect(collect($catalog->available())->firstWhere('uuid', $f['plan']->uuid)['features'])->toBe([['name' => 'Boutiques corrigées', 'value' => '4']]);
    } finally {
        DB::disableQueryLog();
        DB::beginTransaction();
    }
});

test('T25 T35 two independent processes cannot accept an obsolete request or activate it twice', function (bool $edit): void {
    $f = requestFixture();
    $otherAdmin = User::factory()->create();
    $otherAdmin->assignRole(Role::findByName('root', 'central'));
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $database = DB::connection()->getDatabaseName();
    expect($database)->toStartWith('aydra_test_');
    $runtime = storage_path('framework/testing/request-race-'.Str::uuid());
    File::ensureDirectoryExists($runtime);
    $connection = config('database.connections.mysql');
    $environment = ['APP_ENV' => 'testing', 'DB_URL' => false, 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $database,
        'DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'], 'DB_USERNAME' => $connection['username'],
        'DB_PASSWORD' => $connection['password'], 'CACHE_STORE' => 'array', 'APP_CONFIG_CACHE' => $runtime.'/config.php',
        'APP_ROUTES_CACHE' => $runtime.'/routes.php', 'REQUEST_RUNTIME' => $runtime, 'REQUEST_UUID' => $request->uuid,
        'REQUEST_EXPECTED' => $request->managementState(), 'REQUEST_BILLING' => json_encode(Arr::only(config('central.billing'), ['issuer', 'customers', 'tax_policy']), JSON_THROW_ON_ERROR), 'REQUEST_STORAGE' => Storage::disk('local')->path('')];
    $script = <<<'PHP'
    require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $c = config('database.connections.mysql');
    if (!in_array($c['host'], ['127.0.0.1','localhost','::1'], true) || !str_starts_with($c['database'], 'aydra_test_') || !empty($c['url'])) { throw new LogicException('Isolated local database required.'); }
    config(['filesystems.disks.local' => ['driver'=>'local','root'=>getenv('REQUEST_STORAGE'),'throw'=>true]]);
    foreach (json_decode(getenv('REQUEST_BILLING'), true, flags: JSON_THROW_ON_ERROR) as $key => $value) { config(['central.billing.'.$key => $value]); }
    $actor = App\Models\User::where('uuid', getenv('REQUEST_ACTOR'))->firstOrFail();
    $request = App\Models\Central\Subscriptions\SubscriptionRequest::where('uuid', getenv('REQUEST_UUID'))->firstOrFail();
    $service = app(App\Services\Central\Subscriptions\SubscriptionRequestService::class);
    file_put_contents(getenv('REQUEST_RUNTIME').'/ready-'.getmypid(), 'ready');
    $deadline = microtime(true) + 20;
    while (!is_file(getenv('REQUEST_RUNTIME').'/go') && microtime(true) < $deadline) { usleep(10000); }
    if (!is_file(getenv('REQUEST_RUNTIME').'/go')) { throw new RuntimeException('Race barrier timeout'); }
    try {
        if (getenv('REQUEST_ACTION') === 'edit') {
            $service->changePaymentChoice($actor, $request, getenv('REQUEST_EXPECTED'), App\Enums\Central\Subscriptions\PaymentChoiceEnum::EXTERNAL);
        } else {
            $service->accept($actor, $request, getenv('REQUEST_EXPECTED'), json_decode(getenv('REQUEST_DATA'), true, flags: JSON_THROW_ON_ERROR));
        }
        echo 'applied';
    } catch (Illuminate\Validation\ValidationException|Illuminate\Auth\Access\AuthorizationException $e) { echo 'blocked'; }
    PHP;
    $data = ['amount' => '3000.00', 'currency' => 'DZD', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString()];
    DB::commit();
    $processes = [];
    try {
        foreach (['accept', $edit ? 'edit' : 'accept'] as $index => $action) {
            $process = new Process([PHP_BINARY, '-r', $script], base_path(), [...$environment,
                'REQUEST_ACTION' => $action, 'REQUEST_ACTOR' => ($action === 'edit' ? $f['owner'] : ($index === 0 ? $f['actor'] : $otherAdmin))->uuid,
                'REQUEST_DATA' => json_encode($data, JSON_THROW_ON_ERROR)]);
            $process->setTimeout(90)->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 20;
        while (count(glob($runtime.'/ready-*')) < 2 && microtime(true) < $deadline) {
            usleep(10000);
        }
        expect(count(glob($runtime.'/ready-*')))->toBe(2);
        File::put($runtime.'/go', 'go');
        $outcomes = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
            $outcomes[] = trim($process->getOutput());
        }
        expect($outcomes)->toContain('applied');
        if ($edit) {
            expect($outcomes)->toContain('blocked');
        }
        $request->refresh();
        if ($request->status === RequestStatusEnum::ACCEPTED) {
            expect(SaasPayment::count())->toBe(1)->and($request->subscription->status)->toBe(StatusEnum::ACTIVE);
            expect(Activity::where('event', SubscriptionRequestPaymentState::ACCEPTED)->count())->toBe(1);
        } else {
            expect($request->payment_choice)->toBe(PaymentChoiceEnum::EXTERNAL)->and(SaasPayment::count())->toBe(0)
                ->and($request->subscription->status)->toBe(StatusEnum::SCHEDULED);
        }
    } finally {
        foreach ($processes as $process) {
            $process->stop();
        }
        File::deleteDirectory($runtime);
        DB::beginTransaction();
    }
})->with([false, true]);

test('a browser reads the invoice before payment and the receipt after request acceptance', function (bool $cash): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], [...subscriptionRequestInput($f),
        'payment_choice' => ($cash ? PaymentChoiceEnum::CASH : PaymentChoiceEnum::EXTERNAL)->value]);
    $runtime = storage_path('framework/testing/module22-browser-'.Str::uuid());
    foreach (['framework/views', 'framework/cache/data', 'framework/sessions', 'logs', 'app/private'] as $directory) {
        File::ensureDirectoryExists($runtime.'/'.$directory);
    }
    File::copyDirectory(Storage::disk('local')->path(''), $runtime.'/app/private');
    $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
    expect($socket)->not->toBeFalse();
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr($address, ':'), 1);
    $url = 'http://127.0.0.1:'.$port;
    $c = config('database.connections.mysql');
    expect(DB::connection()->getDatabaseName())->toStartWith('aydra_test_');
    $environment = ['APP_ENV' => 'testing', 'APP_URL' => $url, 'SAAS_BASE_DOMAIN' => '127.0.0.1',
        'DB_CONNECTION' => 'mysql', 'DB_URL' => false, 'DB_DATABASE' => DB::connection()->getDatabaseName(),
        'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'], 'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password'],
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'file', 'SESSION_SECURE_COOKIE' => 'false', 'SESSION_DOMAIN' => '(null)',
        'SESSION_COOKIE' => 'module22_'.Str::random(12), 'LARAVEL_STORAGE_PATH' => $runtime, 'MAIL_MAILER' => 'log',
        'APP_CONFIG_CACHE' => $runtime.'/config.php', 'APP_ROUTES_CACHE' => $runtime.'/routes.php'];
    DB::commit();
    $server = new Process([PHP_BINARY, 'artisan', 'serve', '--host=127.0.0.1', '--port='.$port, '--no-reload', '--no-interaction'], base_path(), $environment);
    $server->setTimeout(null);
    try {
        $server->start();
        File::put($runtime.'/proof.pdf', MediaFactory::PDF_CONTENT);
        File::put($runtime.'/ready.json', json_encode(['url' => $url, 'request' => $request->uuid,
            'cash' => $cash, 'proof' => $runtime.'/proof.pdf', 'admin' => $f['actor']->email, 'owner' => $f['owner']->email, 'completion' => $runtime.'/complete.json'], JSON_THROW_ON_ERROR));
        $deadline = microtime(true) + 900;
        while (! is_file($runtime.'/complete.json') && microtime(true) < $deadline && $server->isRunning()) {
            usleep(200000);
        }
        expect(is_file($runtime.'/complete.json'))->toBeTrue($server->getErrorOutput());
        expect($request->refresh()->status)->toBe(RequestStatusEnum::ACCEPTED)
            ->and(SaasPayment::where('transfer_status', TransferStatusEnum::VERIFIED)->count())->toBe(1)
            ->and($request->subscription->status)->toBe(StatusEnum::ACTIVE);
    } finally {
        $server->stop();
        DB::beginTransaction();
        File::deleteDirectory($runtime);
    }
})->with(['cash' => [true], 'external' => [false]])
    ->skip(fn (): bool => getenv('AYDRA_MODULE22_BROWSER') !== '1', 'Requires the isolated interactive browser pilot.');

test('demande requires an initial bank proof before creating any reservation', function (): void {
    $f = requestFixture();
    $before = SubscriptionRequest::count();
    expect(fn () => app(SubscriptionRequestService::class)->create($f['owner'], [
        ...subscriptionRequestInput($f), 'payment_choice' => PaymentChoiceEnum::EXTERNAL->value,
    ]))->toThrow(ValidationException::class);
    expect(SubscriptionRequest::count())->toBe($before)->and(SaasPayment::count())->toBe(0);
});

test('demande retains the initial proof even when fiscal preparation is blocked', function (): void {
    $f = requestFixture();
    config(['central.billing.issuer.name' => []]);
    $request = requestWithInitialProof($f);
    expect($request->status)->toBe(RequestStatusEnum::REVIEW)->and($request->invoice)->toBeNull()
        ->and($request->getAttribute('submitted_payment')['proof_uuid'])->not->toBeNull();
    $url = URL::temporarySignedRoute('owner.subscription-requests.initial-proof', now()->addMinutes(5), ['subscriptionRequest' => $request]);
    $this->actingAs($f['owner'], 'central')->get($url)->assertOk()->assertHeader('content-type', 'application/octet-stream');
    $this->actingAs(User::factory()->create(), 'central')->get($url)->assertForbidden();
});

test('demande a refused unpaid reservation permits a new request and preserves its history', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->reject($f['actor'], $request, $request->managementState(), 'Versement non retrouv?');
    expect($request->subscription->status)->toBe(StatusEnum::CANCELLED);
    $next = $service->create($f['owner'], subscriptionRequestInput($f));
    expect($next->id)->not->toBe($request->id)->and($request->refresh()->getAttribute('decision_reason'))->toBe('Versement non retrouv?')
        ->and($next->subscription->status)->toBe(StatusEnum::SCHEDULED);
});

test('demande replacement preserves old rights until funds documents and receipt are complete', function (int $mode): void {
    $f = requestFixture();
    $old = $f['subscription'];
    $old->forceFill(['status' => StatusEnum::ACTIVE])->save();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], [...subscriptionRequestInput($f), 'transition_mode' => $mode]);
    expect($old->refresh()->status)->toBe(StatusEnum::ACTIVE)->and($request->subscription->agreed_amount)->toBe('3000.00');
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '3000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]);
    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->invoice->status)->toBe(DocumentStatusEnum::ISSUED)
        ->and($request->payment->documents()->where('collection_name', PaymentDocumentService::RECEIPT)->exists())->toBeTrue();
    expect($old->refresh()->status)->toBe($mode === 1 ? StatusEnum::CANCELLED : StatusEnum::ACTIVE)
        ->and($request->subscription->status)->toBe($mode === 1 ? StatusEnum::ACTIVE : StatusEnum::SCHEDULED);
})->with([1, 2]);

test('demande notifications are central private and can be marked read idempotently', function (): void {
    $f = requestFixture();
    $owner = App\Models\Central\Users\User::findOrFail($f['owner']->id);
    $notice = new SubscriptionWorkflowNotification('test_notice', 'Votre demande est reçue.', route('owner.billing.index'));
    $owner->notifyNow($notice, ['database']);
    $notification = $owner->notifications()->sole();
    $this->actingAs($f['actor'], 'central')->patch(route('notifications.read', $notification))->assertForbidden();
    $this->actingAs($owner, 'central')->get(route('notifications.index'))->assertOk()->assertSee('Votre demande est reçue.');
    $this->patch(route('notifications.read', $notification))->assertRedirect(route('notifications.index'));
    $readAt = $notification->refresh()->read_at;
    $this->patch(route('notifications.read', $notification))->assertRedirect();
    expect($notification->refresh()->read_at->equalTo($readAt))->toBeTrue()->and($owner->unreadNotifications()->count())->toBe(0);
});

test('initial bank proofs require financial reading rather than subscription reading alone', function (): void {
    $f = requestFixture();
    $request = requestWithInitialProof($f);
    $reader = User::factory()->create();
    $reader->assignRole(Role::createWithPermissions('subscription-reader-no-proofs', ['saas.subscriptions.view' => 7]));
    $this->actingAs($reader, 'central')->get(route('central.subscription-requests.show', $request))->assertOk()->assertDontSee('Consulter le justificatif initial');
    $this->get(URL::temporarySignedRoute('central.subscription-requests.initial-proof', now()->addMinutes(5), ['subscriptionRequest' => $request]))->assertForbidden();
    $proof = Media::where('uuid', $request->getAttribute('submitted_payment')['proof_uuid'])->sole();
    expect(Gate::forUser($reader)->allows('download', $proof))->toBeFalse();
});

test('administrators accept cash requests without entering financial fields', function (): void {
    Notification::fake();
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $before = now()->startOfSecond();
    $this->actingAs($f['actor'], 'central')->get(route('central.subscription-requests.show', $request))
        ->assertOk()->assertSee('Accepter la demande')->assertSee('Refuser avec motif')
        ->assertDontSee('name="amount"', false)->assertDontSee('name="occurred_at"', false)
        ->assertDontSee('name="received"', false);
    $this->post(route('central.subscription-requests.accept', $request), [
        'expected_state' => $request->managementState(), 'decision_confirmed' => '1',
        'amount' => '0.01', 'occurred_at' => '2099-01-01', 'received' => false,
    ])->assertSessionHasNoErrors()->assertRedirect();
    $request->refresh();
    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->payment->getAttribute('amount'))->toBe('3000.00')
        ->and($request->payment->getAttribute('occurred_at')->greaterThanOrEqualTo($before))->toBeTrue();
});

test('an invoice warning must be acknowledged before an administrative acceptance', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $request->forceFill(['invoice_error' => 'Informations fiscales à vérifier',
        'reference_version' => $request->reference_version + 1])->save();
    $status = $request->status;
    $payments = SaasPayment::count();
    $this->actingAs($f['actor'], 'central')->get(route('central.subscription-requests.show', $request))
        ->assertOk()->assertSee('name="acknowledged"', false);
    $this->post(route('central.subscription-requests.accept', $request), ['expected_state' => $request->managementState()])
        ->assertSessionHasErrors('acknowledged');
    expect($request->refresh()->status)->toBe($status)->and(SaasPayment::count())->toBe($payments);
});

test('an initial external proof receives its submission date automatically and replay preserves it', function (): void {
    $f = requestFixture();
    $payment = manualExternalPayload();
    unset($payment['operation_id'], $payment['currency'], $payment['occurred_at']);
    $input = [...subscriptionRequestInput($f), 'payment_choice' => PaymentChoiceEnum::EXTERNAL->value, 'payment' => $payment];
    $proof = UploadedFile::fake()->image('automatic-date.png');
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], $input, $proof);
    $occurredAt = $request->getAttribute('submitted_payment')['occurred_at'];
    expect($occurredAt)->toBeString()->not->toBeEmpty()
        ->and($request->payment->getAttribute('occurred_at')->toDateTimeString())->toBe($occurredAt);
    $this->travel(1)->minutes();
    $replay = $service->create($f['owner'], $input, $proof);
    expect($replay->id)->toBe($request->id)
        ->and($replay->getAttribute('submitted_payment')['occurred_at'])->toBe($occurredAt)
        ->and(SubscriptionRequest::count())->toBe(1);
});

test('initial proof preview stays private and preserves the download option', function (): void {
    $f = requestFixture();
    $request = requestWithInitialProof($f);
    $media = Media::where('uuid', $request->getAttribute('submitted_payment')['proof_uuid'])->sole();

    foreach (['owner' => $f['owner'], 'central' => $f['actor']] as $prefix => $actor) {
        $this->actingAs($actor, 'central');
        $preview = URL::temporarySignedRoute($prefix.'.subscription-requests.initial-proof', now()->addMinutes(5), ['subscriptionRequest' => $request, 'inline' => 1]);
        $response = $this->get($preview)->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertStreamedContent(Storage::disk($media->disk)->get($media->storage_key));
        expect($response->headers->get('content-disposition'))->toStartWith('inline;');
        $this->get(route($prefix.'.subscription-requests.show', $request))->assertOk()
            ->assertSee('<iframe', false)->assertSee('title="Consulter le justificatif initial"', false);
        $download = URL::temporarySignedRoute($prefix.'.subscription-requests.initial-proof', now()->addMinutes(5), ['subscriptionRequest' => $request]);
        expect($this->get($download)->assertOk()->headers->get('content-disposition'))->toStartWith('attachment;');
        $this->get($download.'&inline=1')->assertForbidden();
    }

    $this->actingAs(User::factory()->create(), 'central')->get($preview)->assertForbidden();
    Storage::disk($media->disk)->put($media->storage_key, 'altered');
    $this->actingAs($f['owner'], 'central')->get(URL::temporarySignedRoute('owner.subscription-requests.initial-proof', now()->addMinutes(5), ['subscriptionRequest' => $request, 'inline' => 1]))->assertStatus(409);
});

test('subscription self-service cancels an unpaid request and allows a new offer without deleting history', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $originalSubscription = $request->subscription;
    $url = route('owner.subscription-requests.cancel', $request);
    $state = $request->managementState();

    $this->actingAs($f['owner'], 'central')->get(route('owner.subscriptions.index'))->assertOk()
        ->assertSee('action="'.$url.'"', false)->assertSee('Modifier l’offre ou la période');
    $this->get(route('owner.subscriptions.show', $originalSubscription))->assertOk()
        ->assertSee('href="'.route('owner.subscription-requests.show', $request).'#modifier"', false);
    $this->actingAs(User::factory()->create(), 'central')->post($url, ['expected_state' => $state])->assertForbidden();
    $this->actingAs($f['owner'], 'central')->post($url, ['expected_state' => str_repeat('0', 64)])->assertSessionHasErrors('conflict');
    expect($request->refresh()->subscription->status)->toBe(StatusEnum::SCHEDULED);
    $this->post($url, ['expected_state' => $state])->assertRedirect(route('owner.subscriptions.index'))->assertSessionHasNoErrors();
    expect($request->refresh()->status)->toBe(RequestStatusEnum::CANCELLED)
        ->and($originalSubscription->refresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($request->periods()->count())->toBe(1);

    $this->post(route('owner.subscriptions.store'), subscriptionRequestInput($f))->assertRedirect()->assertSessionHasNoErrors();
    expect(SubscriptionRequest::where('user_id', $f['owner']->id)->count())->toBe(2)
        ->and($request->refresh()->status)->toBe(RequestStatusEnum::CANCELLED);
});

test('subscription self-service replaces an unpaid period through the existing protected action', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $previous = $request->subscription;
    $data = [...subscriptionRequestInput($f), 'period' => 2, 'expected_amount' => '36000.00', 'expected_state' => $request->managementState()];
    $url = route('owner.subscription-requests.revise', $request);

    $this->actingAs(User::factory()->create(), 'central')->put($url, $data)->assertForbidden();
    $this->actingAs($f['owner'], 'central')->put($url, $data)
        ->assertRedirect(route('owner.subscription-requests.show', $request))->assertSessionHasNoErrors();
    expect($request->refresh()->subscription->period->value)->toBe(2)
        ->and($request->subscription->agreed_amount)->toBe('36000.00')
        ->and($previous->refresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($request->periods()->count())->toBe(2);
    $this->put($url, $data)->assertSessionHasErrors('conflict');
});

test('a merchant can request an immediate replacement of their own paid subscription with confirmation', function (): void {
    $f = requestFixture();
    $active = Subscription::factory()->create([
        'user_id' => $f['owner']->id, 'agreed_amount' => '1000.00', 'status' => StatusEnum::ACTIVE,
        'period_starts_at' => now()->subDays(10), 'period_ends_at' => now()->addDays(20),
    ]);
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $previous = $request->subscription;
    $data = [...subscriptionRequestInput($f), 'period' => 2, 'expected_amount' => '36000.00',
        'transition_mode' => 1, 'source_uuid' => $active->uuid,
        'expected_source_state' => $active->transitionState(), 'expected_state' => $request->managementState()];
    $url = route('owner.subscription-requests.revise', $request);

    $this->actingAs(User::factory()->create(), 'central')->put($url, [...$data, 'confirm_replacement' => 1])->assertForbidden();
    $this->actingAs($f['owner'], 'central')->put($url, $data)->assertSessionHasErrors('confirm_replacement');
    expect($previous->refresh()->status)->toBe(StatusEnum::SCHEDULED);
    $this->put($url, [...$data, 'confirm_replacement' => 1])->assertSessionHasNoErrors()
        ->assertRedirect(route('owner.subscription-requests.show', $request));
    expect($request->refresh()->subscription->transition_mode->value)->toBe(1)
        ->and($active->refresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($previous->refresh()->status)->toBe(StatusEnum::CANCELLED);
});

test('subscription self-service cannot cancel a request with confirmed funds', function (): void {
    $f = requestFixture();
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '3000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]);

    $this->actingAs($f['owner'], 'central')->post(route('owner.subscription-requests.cancel', $request), ['expected_state' => $request->managementState()])->assertForbidden();
    expect($request->refresh()->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->payment->getAttribute('transfer_status'))->toBe(TransferStatusEnum::VERIFIED);
});

function paidScheduledRequestFixture(): array
{
    $f = requestFixture();
    $active = Subscription::factory()->create([
        'user_id' => $f['owner']->id, 'agreed_amount' => '1000.00', 'status' => StatusEnum::ACTIVE,
        'period_starts_at' => now()->subDays(10), 'period_ends_at' => now()->addDays(20),
    ]);
    $service = app(SubscriptionRequestService::class);
    $request = $service->create($f['owner'], subscriptionRequestInput($f));
    $request = $service->accept($f['actor'], $request, $request->managementState(), [
        'amount' => '3000.00', 'received' => true, 'operation_id' => (string) Str::uuid(), 'occurred_at' => now()->toDateTimeString(),
    ]);

    return [...$f, 'active' => $active, 'request' => $request];
}

test('a paid scheduled period can follow the default plan at its date or start immediately', function (bool $early): void {
    $f = paidScheduledRequestFixture();
    $this->seed(FreePlanSeeder::class);
    $default = Plan::where('code', 'free')->sole();
    $default->forceFill(['is_default' => true])->save();
    $next = $f['request']->subscription;
    $invoice = $f['request']->invoice;
    $before = $invoice->getAttributes();
    $this->actingAs($f['owner'], 'central')->post(route('owner.subscriptions.switch-to-default', $f['active']), [
        'expected_state' => $f['active']->transitionState(), 'plan_uuid' => $default->uuid,
        'expected_plan_state' => $default->compositionState($default->features), 'confirmed' => '1',
    ])->assertSessionHasNoErrors();
    $current = Subscription::where('user_id', $f['owner']->id)->where('status', StatusEnum::ACTIVE)->sole();
    if ($early) {
        $this->post(route('owner.subscriptions.start-now', $next), [
            'expected_state' => $next->transitionState(), 'confirmed' => 1,
            'expected_active_uuid' => $current->uuid, 'expected_active_state' => $current->transitionState(),
        ])->assertSessionHasNoErrors();
    } else {
        $this->travelTo($next->period_starts_at->addSecond());
        app(DefaultSubscription::class)->ensure($f['owner']);
    }
    expect($next->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($current->fresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($invoice->refresh()->getAttributes())->toBe($before);
})->with(['immediately' => true, 'at the scheduled date' => false]);

test('an authorized administrator can start a paid scheduled period without changing its documents', function (): void {
    $f = paidScheduledRequestFixture();
    $next = $f['request']->subscription;
    $invoice = $f['request']->invoice;
    $before = $invoice->getAttributes();
    $data = ['expected_state' => $next->transitionState(), 'confirmed' => 1,
        'expected_active_uuid' => $f['active']->uuid, 'expected_active_state' => $f['active']->transitionState()];
    $url = route('central.subscriptions.start-now', $next);
    $this->actingAs(User::factory()->create(), 'central')->post($url, $data)->assertForbidden();
    $this->actingAs($f['actor'], 'central')->get(route('central.subscriptions.show', $next))->assertOk()->assertSee('Activer cette offre maintenant');
    $this->post($url, [...$data, 'expected_active_state' => str_repeat('0', 64)])->assertSessionHasErrors('expected_state');
    $this->post($url, $data)->assertSessionHasNoErrors();
    expect($next->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($f['active']->fresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($invoice->refresh()->getAttributes())->toBe($before);
});

test('planned activation starts a full paid period now without rewriting financial history', function (): void {
    $f = paidScheduledRequestFixture();
    $next = $f['request']->subscription;
    $invoice = $f['request']->invoice;
    $invoiceBefore = $invoice->getAttributes();
    $paymentBefore = $f['request']->payment->getAttributes();
    $requestBefore = $f['request']->getAttributes();
    $periodBefore = [$next->period_starts_at->toISOString(), $next->period_ends_at->toISOString()];
    $url = route('owner.subscriptions.start-now', $next);
    $data = ['expected_state' => $next->transitionState(), 'confirmed' => 1,
        'expected_active_uuid' => $f['active']->uuid, 'expected_active_state' => $f['active']->transitionState()];

    $this->actingAs($f['owner'], 'central')->get(route('owner.subscriptions.show', $next))->assertOk()
        ->assertSee('Appliquer ce plan maintenant')->assertSee($f['active']->plan->name)
        ->assertSee($f['active']->period_ends_at->format('d/m/Y H:i'));
    $this->freezeSecond();
    $this->post($url, $data)->assertRedirect(route('owner.subscriptions.show', $next))->assertSessionHasNoErrors();
    $next->refresh();
    expect($next->status)->toBe(StatusEnum::ACTIVE)
        ->and($next->effectiveStartsAt()->isSameSecond(now()))->toBeTrue()
        ->and($next->effectiveEndsAt()->equalTo($next->effectiveStartsAt()->addMonthNoOverflow()))->toBeTrue()
        ->and($f['active']->refresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and([$next->period_starts_at->toISOString(), $next->period_ends_at->toISOString()])->toBe($periodBefore)
        ->and($invoice->refresh()->getAttributes())->toBe($invoiceBefore)
        ->and($f['request']->payment->refresh()->getAttributes())->toBe($paymentBefore)
        ->and($f['request']->refresh()->getAttributes())->toBe($requestBefore)
        ->and(Subscription::whereKey($next->id)->currentlyEffective()->exists())->toBeTrue();
    $this->post($url, $data)->assertForbidden();
});

test('planned activation requires ownership confirmation and unchanged current rights', function (): void {
    $f = paidScheduledRequestFixture();
    $next = $f['request']->subscription;
    $url = route('owner.subscriptions.start-now', $next);
    $data = ['expected_state' => $next->transitionState(), 'confirmed' => 1,
        'expected_active_uuid' => $f['active']->uuid, 'expected_active_state' => $f['active']->transitionState()];
    $this->actingAs(User::factory()->create(), 'central')->post($url, $data)->assertForbidden();
    $this->actingAs($f['owner'], 'central')->post($url, Arr::except($data, 'confirmed'))->assertSessionHasErrors('confirmed');
    $this->post($url, [...$data, 'expected_active_state' => str_repeat('0', 64)])->assertSessionHasErrors('expected_state');
    expect($next->refresh()->status)->toBe(StatusEnum::SCHEDULED)
        ->and($f['active']->refresh()->status)->toBe(StatusEnum::ACTIVE);
});

test('planned activation cannot bypass full payment for a pending request', function (): void {
    $f = requestFixture();
    $request = app(SubscriptionRequestService::class)->create($f['owner'], subscriptionRequestInput($f));
    $this->actingAs($f['owner'], 'central')->post(route('owner.subscriptions.start-now', $request->subscription), [
        'expected_state' => $request->subscription->transitionState(), 'confirmed' => 1,
    ])->assertForbidden();
    expect($request->subscription->refresh()->status)->toBe(StatusEnum::SCHEDULED);
});

test('external request accepts only after proof review and without bank fields', function (): void {
    Notification::fake();
    $f = requestFixture();
    $request = requestWithInitialProof($f);
    $this->actingAs($f['actor'], 'central')->get(route('central.subscription-requests.show', $request))
        ->assertOk()->assertSee('name="proof_reviewed"', false)
        ->assertDontSee('name="account"', false)->assertDontSee('name="reference"', false)
        ->assertDontSee('name="received"', false);
    $decision = ['expected_state' => $request->managementState(), 'decision_confirmed' => '1',
        'expected_payment_state' => $request->payment->managementState()];
    $url = route('central.subscription-requests.accept', $request);
    $this->post($url, $decision)->assertSessionHasErrors('proof_reviewed');
    expect($request->refresh()->status)->toBe(RequestStatusEnum::REVIEW);
    $this->post($url, [...$decision, 'proof_reviewed' => '1'])->assertSessionHasNoErrors()->assertRedirect();
    $request->refresh();
    expect($request->status)->toBe(RequestStatusEnum::ACCEPTED)
        ->and($request->payment->getAttribute('transfer_status'))->toBe(TransferStatusEnum::VERIFIED)
        ->and($request->payment->getAttribute('amount'))->toBe('3000.00')
        ->and($request->payment->getAttribute('transfer_reference'))->toBeNull()
        ->and($request->payment->getAttribute('financial_account_key'))->toBeNull()
        ->and($request->payment->documents()->where('collection_name', PaymentDocumentService::RECEIPT)->exists())->toBeTrue();
    expect(DB::table('saas_payment_proof_claims')->where('payment_id', $request->payment->id)->exists())->toBeTrue();
});

test('identical original external proof cannot settle two owners requests', function (): void {
    Notification::fake();
    $f = requestFixture();
    $first = requestWithInitialProof($f);
    $proof = app(PaymentDocumentService::class)->retainedProof($first);
    $bytes = $proof->getContent();
    $approve = fn ($request) => $this->post(route('central.subscription-requests.accept', $request), [
        'expected_state' => $request->managementState(),
        'expected_payment_state' => $request->payment->managementState(), 'proof_reviewed' => '1', 'decision_confirmed' => '1',
    ]);
    $this->actingAs($f['actor'], 'central');
    $approve($first)->assertSessionHasNoErrors();
    $first->refresh();
    expect($first->status)->toBe(RequestStatusEnum::ACCEPTED);

    $owner = User::factory()->create();
    $owner->forceFill(['legal_address' => 'Adresse fictive de test', 'nif' => '223456789012345',
        'legal_verification_status' => $f['owner']->legal_verification_status, 'legal_verified_at' => now()->subDay(),
        'legal_verified_by_id' => $f['actor']->id, 'legal_profile_version' => 1])->save();
    $customers = config('central.billing.customers', []);
    $customers[$owner->uuid] = [...$customers[$f['owner']->uuid], 'name' => trim($owner->first_name.' '.$owner->last_name),
        'nif' => $owner->getAttribute('nif')];
    config(['central.billing.customers' => $customers]);
    $data = manualExternalPayload();
    unset($data['operation_id'], $data['currency']);
    $second = app(SubscriptionRequestService::class)->create($owner, [
        ...subscriptionRequestInput($f), 'payment_choice' => PaymentChoiceEnum::EXTERNAL->value, 'payment' => $data,
    ], UploadedFile::fake()->createWithContent('duplicate.png', $bytes));
    $approve($second)->assertSessionHasErrors();
    expect($second->refresh()->status)->not->toBe(RequestStatusEnum::ACCEPTED)
        ->and($second->payment->getAttribute('transfer_status'))->not->toBe(TransferStatusEnum::VERIFIED);
});
