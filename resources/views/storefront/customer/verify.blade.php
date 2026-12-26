<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Vérifier mon e-mail</title>@vite('resources/css/app.css')</head>
<body class="min-h-screen bg-indigo-50 text-indigo-950"><main class="mx-auto max-w-lg px-4 py-12">
    <a href="{{ route('tenant.storefront.customer.login') }}" class="text-sm font-semibold text-indigo-700">← Retour</a>
    <form method="post" action="{{ route('tenant.storefront.customer.verify.store') }}" class="mt-6 space-y-5 rounded-2xl bg-white p-6 shadow-sm">@csrf
        <h1 class="text-2xl font-semibold">Vérifiez votre e-mail</h1>
        <p>{{ session('status', 'Saisissez le code reçu par e-mail.') }}</p>
        @error('code')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
        <label class="block text-sm font-medium">Code à 6 chiffres *<input class="mt-1 w-full rounded-lg border-indigo-200" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>
        <button class="rounded-lg bg-indigo-700 px-5 py-2.5 font-semibold text-white">Valider</button>
    </form>
</main></body></html>
