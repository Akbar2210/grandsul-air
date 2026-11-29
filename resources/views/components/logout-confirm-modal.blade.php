@props(['model' => 'logoutModal', 'compact' => false])

<template x-teleport="body">
    <div
        x-show="{{ $model }}"
        @keydown.escape.window="{{ $model }} = false"
        class="fixed inset-0 z-[999] flex items-center justify-center p-4 bg-[#0F172A]/60"
        style="display: none;"
        x-transition:enter="transition ease-out duration-150"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-100"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
    >
        <div
            class="bg-white rounded-2xl border border-[#CBD5E1] shadow-xl w-full {{ $compact ? 'max-w-[300px] p-4 space-y-3.5' : 'max-w-sm p-5 sm:p-6 space-y-4' }}"
            @click.away="{{ $model }} = false"
        >
            <div>
                <h3 class="text-sm font-bold text-[#0F172A]">Yakin ingin keluar?</h3>
                <p class="text-xs text-[#64748B] mt-1 leading-relaxed">Anda perlu masuk kembali menggunakan akun Anda untuk mengakses sistem.</p>
            </div>

            <div class="grid grid-cols-2 gap-2.5 pt-2.5 border-t border-[#F1F5F9]">
                <button
                    type="button"
                    @click="{{ $model }} = false"
                    class="w-full py-2.5 px-3 rounded-xl border border-[#CBD5E1] bg-white hover:bg-[#F8FAFC] text-[#334155] font-semibold text-xs transition-colors cursor-pointer"
                >
                    Tidak
                </button>
                <form method="POST" action="{{ route('logout') }}" class="m-0">
                    @csrf
                    <button
                        type="submit"
                        class="w-full py-2.5 px-3 rounded-xl bg-[#DC2626] hover:bg-[#B91C1C] text-white font-semibold text-xs shadow-xs transition-colors cursor-pointer"
                    >
                        Ya, Keluar
                    </button>
                </form>
            </div>
        </div>
    </div>
</template>
