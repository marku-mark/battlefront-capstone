@props(['auto' => false])

<script nonce="{{ Vite::cspNonce() }}">
    document.querySelector('[data-print-document]')?.addEventListener('click', () => window.print());

    @if ($auto)
        window.addEventListener('load', async () => {
            if (document.fonts) await document.fonts.ready;
            window.print();
        }, { once: true });
    @endif
</script>
