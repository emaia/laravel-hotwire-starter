@props(['label', 'variant' => 'default', 'size' => 'default'])

<hw:button type="submit" :variant="$variant" :size="$size" :aria-label="$label" busy {{ $attributes }}>
    {{ $label }}
</hw:button>
