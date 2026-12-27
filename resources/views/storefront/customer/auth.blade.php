<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Mon compte</title>@vite('resources/css/app.css')</head>
<body class="min-h-screen bg-indigo-50 text-indigo-950"><main class="mx-auto max-w-4xl px-4 py-12">
    <a href="{{ route('tenant.home') }}" class="text-sm font-semibold text-indigo-700">← Retour à la boutique</a>
    <h1 class="mt-6 text-3xl font-semibold">Votre compte boutique</h1>
    <p class="mt-2 text-indigo-700">Connectez-vous avec un code reçu par e-mail pour retrouver votre profil et vos commandes associées à ce compte.</p>
    @if (session('status'))<p role="status" class="mt-5 rounded-xl bg-white p-4">{{ session('status') }}</p>@endif
    @if ($errors->any())<div role="alert" class="mt-5 rounded-xl bg-red-50 p-4 text-red-800">{{ $errors->first() }}</div>@endif
    <div class="mt-8 grid items-start gap-6 md:grid-cols-2">
        <form method="post" action="{{ route('tenant.storefront.customer.code.request') }}" class="space-y-4 rounded-2xl bg-white p-6 shadow-sm">@csrf
            <h2 class="text-xl font-semibold">Déjà inscrit ?</h2><p class="text-sm text-indigo-700">Saisissez votre e-mail pour recevoir un code à usage unique.</p>
            <label class="block text-sm font-medium">E-mail *<input class="mt-1 w-full rounded-lg border-indigo-200" type="email" name="email" required maxlength="255" autocomplete="email"></label>
            <button class="rounded-lg bg-indigo-700 px-5 py-2.5 font-semibold text-white">Recevoir mon code</button>
        </form>
        <form method="post" action="{{ route('tenant.storefront.customer.code.request') }}" class="space-y-4 rounded-2xl bg-white p-6 shadow-sm">@csrf<input type="hidden" name="register" value="1">
            <h2 class="text-xl font-semibold">Créer mon compte</h2><p class="text-sm text-indigo-700">Un code envoyé par e-mail permettra de vérifier votre compte.</p>
            <label class="block text-sm font-medium">Prénom *<input class="mt-1 w-full rounded-lg border-indigo-200" name="first_name" required maxlength="100" autocomplete="given-name" value="{{ old('first_name') }}"></label>
            <label class="block text-sm font-medium">Nom *<input class="mt-1 w-full rounded-lg border-indigo-200" name="last_name" required maxlength="100" autocomplete="family-name" value="{{ old('last_name') }}"></label>
            <label class="block text-sm font-medium">E-mail *<input class="mt-1 w-full rounded-lg border-indigo-200" type="email" name="email" required maxlength="255" autocomplete="email" value="{{ old('email') }}"></label>
            <label class="block text-sm font-medium">Téléphone *<input class="mt-1 w-full rounded-lg border-indigo-200" type="tel" name="phone" required autocomplete="tel" value="{{ old('phone') }}"></label>
            <button class="rounded-lg bg-indigo-700 px-5 py-2.5 font-semibold text-white">Créer mon compte</button>
        </form>
    </div>
</main></body></html>
