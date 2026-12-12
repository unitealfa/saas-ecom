@foreach ($images as $image)
    @if (isset($image['url']) && is_string($image['url']) && str_starts_with($image['url'], '/') && ! str_starts_with($image['url'], '//'))
        <img src="{{ $image['url'] }}" alt="{{ $image['alt'] ?? '' }}" @if (! empty($image['uuid'])) data-storefront-image="{{ $image['uuid'] }}" @endif class="{{ $imageClass ?? 'h-auto w-full rounded-lg object-cover' }}" loading="lazy">
    @endif
@endforeach
