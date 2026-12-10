@php
    $ajLogoSvg = '<svg viewBox="0 0 100 96" xmlns="http://www.w3.org/2000/svg">'
        . '<path d="M50 6L10 34V88H90V34L50 6Z" stroke="#000000" stroke-width="4" fill="none"/>'
        . '<path d="M50 16L20 38V80H80V38L50 16Z" stroke="#555555" stroke-width="1.5" fill="none"/>'
        . '<text x="50" y="67" text-anchor="middle" font-family="Georgia, Times New Roman, serif" font-size="35" font-weight="bold" fill="#000000">AJ</text>'
        . '</svg>';
    $ajLogoSrc = 'data:image/svg+xml;base64,'.base64_encode($ajLogoSvg);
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
