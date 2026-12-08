<?php

namespace App\Http\Controllers\Central\Owner\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\Subscriptions\QuotaChoiceRequest;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Central\Subscriptions\QuotaChoices;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class QuotaChoiceController extends Controller
{
    private const UNAVAILABLE = 'Impossible d’appliquer vos choix pour le moment, réessayez dans quelques instants.';

    public function __construct(private readonly QuotaChoices $choices, private readonly DefaultSubscription $subscriptions) {}

    public function show(): Response|RedirectResponse
    {
        try {
            $owner = $this->centralActor();
            $this->subscriptions->ensure($owner);
            if (! DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists()) {
                return to_route('dashboard')->with('status', 'La transition de quotas a été actualisée.');
            }
            $data = $this->choices->page($owner);
        } catch (RuntimeException $error) {
            $this->reportUnavailable($error);
            $data = ['unavailable' => self::UNAVAILABLE];
        }

        return response()->view('central.pages.owner.subscriptions.quota-choices', $data)
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(QuotaChoiceRequest $request): RedirectResponse
    {
        try {
            $this->choices->save($this->centralActor(), $request->integer('version'), $request->validated('choices', []));
        } catch (RuntimeException $error) {
            $this->reportUnavailable($error);

            return to_route('owner.quota-choices.show')->withInput()->with('quota_retry', self::UNAVAILABLE);
        }

        return to_route('owner.quota-choices.show');
    }

    public function restart(QuotaChoiceRequest $request): RedirectResponse
    {
        $this->choices->restart($this->centralActor(), $request->integer('version'));

        return to_route('owner.quota-choices.show');
    }

    public function restore(): RedirectResponse
    {
        $this->choices->restore($this->centralActor());

        return to_route('owner.quota-choices.show');
    }

    public function finish(QuotaChoiceRequest $request): RedirectResponse
    {
        try {
            $this->choices->finish($this->centralActor(), $request->integer('version'));
        } catch (RuntimeException $error) {
            $this->reportUnavailable($error);

            return to_route('owner.quota-choices.show')->with('quota_retry', self::UNAVAILABLE);
        }

        return to_route('dashboard')->with('status', 'Vos choix de quotas ont été appliqués.');
    }

    private function reportUnavailable(RuntimeException $error): void
    {
        if ($error instanceof HttpExceptionInterface || $error instanceof ModelNotFoundException) {
            throw $error;
        }
        report($error);
    }
}
