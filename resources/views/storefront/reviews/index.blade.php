<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Avis — {{ $product->name }}</title>@vite(['resources/css/app.css', 'resources/js/app.js'])</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <main class="mx-auto max-w-3xl space-y-8 px-5 py-10">
        <a class="text-indigo-700 underline" href="{{ route('tenant.home', absolute: false) }}">Retour à la boutique</a>
        <header><p class="text-sm text-indigo-700">Avis produit</p><h1 class="text-3xl font-semibold">{{ $product->name }}</h1>
            <p class="mt-2">{{ $summary->review_count }} avis @if ($summary->review_count) · {{ number_format($summary->average_note, 1, ',', ' ') }}/5 @endif</p></header>
        @if (session('status'))<p role="status" class="rounded-lg bg-emerald-100 p-4 text-emerald-900">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="rounded-lg bg-red-100 p-4 text-red-900">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <section class="space-y-4"><h2 class="text-xl font-semibold">Avis publiés</h2>
            @forelse ($reviews as $review)<article class="rounded-xl border border-indigo-100 bg-white p-5"><p class="font-semibold">{{ $review->display_name }} · {{ $review->note }}/5</p><p class="mt-2 whitespace-pre-line">{{ $review->comment }}</p></article>@empty<p>Aucun avis publié pour le moment.</p>@endforelse
            {{ $reviews->links() }}
        </section>
        <section class="rounded-xl border border-indigo-100 bg-white p-5"><h2 class="text-xl font-semibold">Donner votre avis</h2><p class="mt-1 text-sm">Votre avis sera examiné avant publication.</p>
            <form method="POST" action="{{ route('tenant.storefront.reviews.store', $product->uuid, false) }}" class="mt-4 space-y-4">@csrf
                <label class="block">Votre nom *<input class="mt-1 block w-full rounded border border-indigo-200 p-2" name="display_name" maxlength="255" value="{{ old('display_name') }}" required></label>
                <label class="block">Note sur 5 *<input class="mt-1 block w-full rounded border border-indigo-200 p-2" type="number" name="note" min="1" max="5" value="{{ old('note') }}" required></label>
                <label class="block">Votre avis *<textarea class="mt-1 block w-full rounded border border-indigo-200 p-2" name="comment" maxlength="8000" required>{{ old('comment') }}</textarea></label>
                <button class="rounded bg-indigo-700 px-4 py-2 font-semibold text-white" type="submit">Envoyer l’avis</button>
            </form>
        </section>
    </main>
</body></html>
