@if (request()->isSecure() && \App\Services\DevicePasswordVault::capabilities(auth()->user())['can_reveal'])
<section class="card mb-3" wire:key="password-{{ $managePassword ? 'edit' : 'view' }}-{{ $vaultId }}"
         wire:ignore x-data="devicePasswordPanel" data-url="{{ route('vault.web.access', [$vaultId, 'reveal']) }}"
         data-confirm="{{ route('vault.web.confirm') }}" data-result="{{ route('vault.web.result') }}"
         data-messages="{{ json_encode(__('vault.messages')) }}">
    <div class="card-body">
        <h6><i class="ri-key-2-line me-1"></i>{{ __('vault.section') }}</h6>
        @if ($managePassword)
            <input x-ref="value" type="password" class="form-control mb-2" aria-label="{{ __('vault.section') }}"
                   autocomplete="new-password" x-on:keydown.enter.prevent.stop="begin('save')">
            <button type="button" class="btn btn-sm btn-primary" :disabled="busy" @click="begin('save')">{{ __('vault.save') }}</button>
            <button type="button" class="btn btn-sm btn-outline-danger" :disabled="busy"
                    @click="if (confirm(@js(__('vault.remove_question')))) begin('delete')">{{ __('vault.remove') }}</button>
        @else
            <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="begin('reveal')">{{ __('vault.show') }}</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="busy" @click="begin('copy')">{{ __('vault.copy') }}</button>
            <code x-text="shown" class="ms-2" style="white-space:pre-wrap"></code>
        @endif
        <div x-show="methods.length" x-cloak class="mt-2">
            <template x-if="methods.includes('password')"><div>
                <label class="form-label">{{ __('vault.account') }}
                    <input type="password" autocomplete="current-password" x-ref="account" class="form-control"
                           @keydown.enter.prevent.stop="confirmLocal()">
                </label>
                <button type="button" class="btn btn-sm btn-primary" :disabled="busy" @click="confirmLocal()">{{ __('vault.confirm') }}</button>
            </div></template>
            <button type="button" x-show="methods.includes('oidc')" class="btn btn-sm btn-outline-secondary"
                    :disabled="busy" @click="confirmSso()">{{ __('vault.sso') }}</button>
            <button type="button" class="btn btn-sm btn-link" @click="reset()">{{ __('common.cancel') }}</button>
        </div>
        <a x-show="browserUrl" x-cloak :href="browserUrl" target="_blank" rel="noopener noreferrer">{{ __('vault.sso') }}</a>
        <div role="status" class="small mt-1" x-text="message"></div>
    </div>
</section>
@endif
