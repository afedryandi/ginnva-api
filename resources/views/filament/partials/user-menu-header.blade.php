{{--
    Kepala menu avatar: siapa yang sedang masuk (inisial, nama, peran, toko), supaya staf yang berbagi perangkat langsung tahu
    akun mana yang aktif. Dipasang lewat hook USER_MENU_PROFILE_BEFORE di dalam panel dropdown Filament. Gaya polos (.um-),
    bukan Tailwind, karena panel memakai CSS Filament terkompilasi.
--}}
@php
    $user = auth()->user();
    $role = $user->primaryRoleName();
    $roleLabel = $role ? ucwords(str_replace('_', ' ', $role)) : null;
    $meta = collect([$roleLabel, $user->store?->name])->filter()->implode(' · ');
@endphp
<div class="um-head">
    <x-filament-panels::avatar.user :user="$user" size="lg" />
    <div class="um-id">
        <div class="um-name">{{ $user->name }}</div>
        @if ($meta !== '')
            <div class="um-meta">{{ $meta }}</div>
        @endif
        <div class="um-mail">{{ $user->email ?: $user->phone }}</div>
    </div>
</div>
<style>
    .um-head { display: flex; align-items: center; gap: .75rem; padding: .75rem .75rem .875rem; border-bottom: 1px solid var(--tb-line, rgba(var(--gray-200), .8)); margin-bottom: .25rem; min-width: 16rem; }
    .um-id { min-width: 0; }
    .um-name { font-size: .875rem; font-weight: 600; line-height: 1.25; overflow-wrap: anywhere; color: rgb(var(--gray-950)); }
    .um-meta { margin-top: .125rem; font-size: .75rem; color: rgb(var(--gray-500)); }
    .um-mail { margin-top: .125rem; font-size: .75rem; color: rgb(var(--gray-500)); overflow-wrap: anywhere; }
    .dark .um-name { color: #fff; }
    .dark .um-head { border-bottom-color: rgba(255, 255, 255, .08); }
</style>
