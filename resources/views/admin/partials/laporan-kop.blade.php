@php
    $ajKopPath = public_path('images/logo-arista-kop.jpg');
    $ajLogoSrc = is_file($ajKopPath)
        ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($ajKopPath))
        : asset('images/logo-arista-kop.jpg');
@endphp

<div class="kop-wrap">
    <table class="kop-table">
        <tr>
            <td class="kop-logo-cell">
                <img src="{{ $ajLogoSrc }}" alt="Logo PT. Arista Jaya" class="kop-logo-img">
            </td>
            <td class="kop-text-cell">
                <p class="kop-company">PT. ARISTA JAYA</p>
                <p class="kop-tagline">General Kontraktor &amp; Real Estate &bull; Unit Pengelolaan Air Grand Sulawesi Parepare</p>
                <p class="kop-address">KANTOR PUSAT : Jl. Tun Abdul Razak - Perum Bumi Aroepala Ruko 10-12 Telp/Fax. 2079998-8223011 Gowa</p>
                <p class="kop-address">CABANG PAREPARE : Jl. Jend. M. Yusuf / Lingkar Blok A No. 12 Kel. Lompoe - Kec. Bacukiki - Telp. 0421-3313537</p>
            </td>
        </tr>
    </table>
</div>
