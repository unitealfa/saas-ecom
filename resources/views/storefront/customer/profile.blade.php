<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Mon profil</title>@vite('resources/css/app.css')</head>
<body class="min-h-screen bg-indigo-50 text-indigo-950"><main class="mx-auto max-w-lg px-4 py-12">
    <a href="{{ route('tenant.home') }}" class="text-sm font-semibold text-indigo-700">← Retour à la boutique</a>
    <form method="post" action="{{ route('tenant.storefront.customer.update') }}" class="mt-6 space-y-4 rounded-2xl bg-white p-6 shadow-sm">@csrf @method('PUT')
        <h1 class="text-2xl font-semibold">Mon profil</h1>
        @if (session('status'))<p role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())<p role="alert" class="text-red-700">{{ $errors->first() }}</p>@endif
        <p class="text-sm text-indigo-700">{{ $customer->email }}</p>
        <label class="block text-sm font-medium">Prénom *<input class="mt-1 w-full rounded-lg border-indigo-200" name="first_name" required maxlength="100" value="{{ old('first_name', $customer->first_name) }}"></label>
        <label class="block text-sm font-medium">Nom *<input class="mt-1 w-full rounded-lg border-indigo-200" name="last_name" required maxlength="100" value="{{ old('last_name', $customer->last_name) }}"></label>
        <label class="block text-sm font-medium">Téléphone *<input class="mt-1 w-full rounded-lg border-indigo-200" type="tel" name="phone" required value="{{ old('phone', $customer->phone) }}"></label>
        <button class="rounded-lg bg-indigo-700 px-5 py-2.5 font-semibold text-white">Enregistrer</button>
    </form>
    <a href="{{ route('tenant.storefront.customer.orders', absolute: false) }}" class="mt-4 inline-block font-semibold text-indigo-700">Mes commandes</a>
    <form method="post" action="{{ route('tenant.storefront.customer.logout') }}" class="mt-4">@csrf<button class="font-semibold text-indigo-700">Se déconnecter</button></form>
</main></body></html>
