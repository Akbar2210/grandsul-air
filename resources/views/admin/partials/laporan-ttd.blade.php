<table class="ttd-table">
    <tr>
        <td style="width: 58%;"></td>
        <td class="ttd-col">
            <p class="ttd-loc">Parepare, {{ now()->translatedFormat('d F Y') }}</p>
            <p class="ttd-title">Pengelola Operasional,</p>
            <div class="ttd-space"></div>
            <p class="ttd-name">{{ Auth::user()->name ?? 'Admin Pengelola Air' }}</p>
            <p class="ttd-role">PT. Arista Jaya</p>
        </td>
    </tr>
</table>

<div class="doc-footer">
    Dokumen resmi dicetak melalui Sistem Pengelolaan Air Terintegrasi Grand Sulawesi Parepare &bull; {{ now()->translatedFormat('d F Y, H:i') }} WITA
</div>
