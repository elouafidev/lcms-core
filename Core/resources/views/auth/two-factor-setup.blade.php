@extends('layouts.app')

@section('title', __('Activer la double authentification') . ' — ' . config('app.name', 'LCMS Core'))

@section('content')
<div class="w-full max-w-md mx-auto my-auto py-12">
    <!-- Header Logo & Title -->
    <div class="text-center mb-8">
        <div class="inline-flex items-center justify-center w-16 h-16 rounded-2xl bg-gradient-to-tr from-blue-600/20 to-indigo-500/20 border border-blue-500/30 shadow-xl shadow-blue-500/10 mb-4">
            <svg class="w-8 h-8 text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
            </svg>
        </div>
        @isset($recoveryCodes)
            <h1 class="text-2xl font-extrabold text-white tracking-tight">{{ __('Double authentification activée') }}</h1>
            <p class="text-sm text-slate-400 mt-1.5">
                {{ __('Conservez ces codes de récupération en lieu sûr. Chacun remplace une fois le code de votre application si vous la perdez. Ils ne seront plus affichés.') }}
            </p>
        @else
            <h1 class="text-2xl font-extrabold text-white tracking-tight">{{ __('Activer la double authentification') }}</h1>
            <p class="text-sm text-slate-400 mt-1.5">
                @if($required)
                    {{ __('La politique de sécurité du site impose la double authentification (2FA) à votre compte avant l’accès à l’administration.') }}
                @else
                    {{ __('Protégez votre compte avec un code temporaire demandé à chaque connexion.') }}
                @endif
            </p>
        @endisset
    </div>

    <div class="bg-slate-900/80 border border-slate-800 rounded-2xl p-7 sm:p-8 shadow-2xl backdrop-blur-xl">
        @isset($recoveryCodes)
            <!-- Recovery codes, shown once -->
            <ul class="grid grid-cols-2 gap-2" id="recovery-codes">
                @foreach($recoveryCodes as $recoveryCode)
                    <li class="px-3 py-2 rounded-lg bg-[#050914] border border-slate-800 text-center font-mono text-sm text-white select-all">{{ $recoveryCode }}</li>
                @endforeach
            </ul>

            <a
                href="{{ $continueUrl }}"
                class="mt-6 w-full py-3 px-4 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-white font-bold text-sm shadow-lg shadow-blue-500/25 transition-all flex items-center justify-center gap-2"
            >
                <span>{{ __('J’ai conservé mes codes, continuer') }}</span>
            </a>
        @else
            <!-- Step 1: scan the key -->
            <p class="text-xs font-semibold text-slate-300 mb-3">
                {{ __('1. Scannez ce QR code avec votre application d’authentification (Google Authenticator, Aegis, 1Password…).') }}
            </p>
            <div class="flex justify-center">
                <div class="bg-white p-3 rounded-xl" id="two-factor-qr-code">
                    {!! $qrCodeSvg !!}
                </div>
            </div>
            <p class="mt-3 text-xs text-slate-400 text-center">
                {{ __('Ou saisissez cette clé :') }}
                <code class="block mt-1 font-mono text-sm text-slate-200 break-all select-all">{{ $secret }}</code>
            </p>

            <!-- Step 2: confirm with a first code -->
            <form class="space-y-5 mt-6 pt-6 border-t border-slate-800/80" method="POST" action="{{ route('2fa.setup.store') }}">
                @csrf

                <div>
                    <label for="code" class="block text-xs font-semibold text-slate-300 mb-2">
                        {{ __('2. Saisissez le code à 6 chiffres affiché par l’application') }}
                    </label>
                    <input
                        id="code"
                        name="code"
                        type="text"
                        inputmode="numeric"
                        autofocus
                        autocomplete="one-time-code"
                        placeholder="123456"
                        class="w-full px-4 py-3 rounded-xl bg-[#050914] border @error('code') border-rose-500 @else border-slate-800 @enderror text-center font-mono text-xl tracking-widest text-white placeholder-slate-600 focus:outline-none focus:border-blue-500 transition-colors"
                        required
                    >
                    @error('code')
                        <p class="mt-2 text-xs text-rose-400 flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd" />
                            </svg>
                            <strong>{{ $message }}</strong>
                        </p>
                    @enderror
                </div>

                <button
                    type="submit"
                    class="w-full py-3 px-4 rounded-xl bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-white font-bold text-sm shadow-lg shadow-blue-500/25 transition-all transform active:scale-[0.98] flex items-center justify-center gap-2"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                    </svg>
                    <span>{{ __('Activer la double authentification') }}</span>
                </button>
            </form>
        @endisset
    </div>

    <!-- Log out -->
    <form class="text-center mt-6" method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="text-xs text-slate-500 hover:text-slate-300 transition-colors inline-flex items-center gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
            </svg>
            {{ __('Se déconnecter') }}
        </button>
    </form>
</div>
@endsection
