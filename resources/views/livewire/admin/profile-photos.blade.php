<div>
    <x-admin.page-head :title="__('admin.profile_photos.title')" :sub="trans_choice('admin.profile_photos.waiting', $members->total(), ['count' => $members->total()])" />

    <div class="ad-stack">
        @forelse ($members as $member)
            <x-admin.card flush wire:key="photo-{{ $member->id }}">
                <div class="ad-card__body">
                    <div class="ad-row" style="gap:12px">
                        <div style="flex:1;min-inline-size:0">
                            <div style="font-weight:700"><bdi>{{ $member->full_name }}</bdi></div>
                            <div class="ad-muted" style="font-size:12.5px">
                                {{ $member->driverProfile ? __('admin.profile_photos.driver_hint') : __('admin.profile_photos.passenger_hint') }}
                            </div>
                        </div>
                    </div>

                    @if ($maySeePhotos)
                        <div class="ad-row" style="gap:16px;margin-block-start:12px">
                            <figure>
                                <img src="{{ route('admin.files.uploaded-photo', $member) }}" alt="{{ __('admin.profile_photos.new_photo') }}" width="128" height="128" loading="lazy">
                                <figcaption class="ad-muted">{{ __('admin.profile_photos.new_photo') }}</figcaption>
                            </figure>
                            @if ($member->profile_photo_path)
                                <figure>
                                    <img src="{{ route('admin.files.photo', $member) }}" alt="{{ __('admin.profile_photos.selfie') }}" width="128" height="128" loading="lazy">
                                    <figcaption class="ad-muted">{{ __('admin.profile_photos.selfie') }}</figcaption>
                                </figure>
                            @endif
                        </div>
                    @endif

                    @if ($mayDecide)
                        <div class="ad-row" style="gap:8px;margin-block-start:12px">
                            <button type="button" class="ad-btn ad-btn--primary" wire:click="approve('{{ $member->id }}')">{{ __('admin.profile_photos.approve') }}</button>
                            <button type="button" class="ad-btn" wire:click="openRejection('{{ $member->id }}')">{{ __('admin.profile_photos.reject') }}</button>
                        </div>

                        @if ($rejectingId === $member->id)
                            <form wire:submit="reject" class="ad-stack" style="margin-block-start:12px">
                                <label class="ad-label" for="photo-reason">{{ __('admin.queue.reason') }}</label>
                                <input id="photo-reason" class="ad-input" type="text" wire:model="reason" maxlength="255">
                                @error('reason') <p class="ad-error">{{ $message }}</p> @enderror
                                <button type="submit" class="ad-btn ad-btn--danger">{{ __('admin.profile_photos.reject') }}</button>
                            </form>
                        @endif
                    @endif
                </div>
            </x-admin.card>
        @empty
            <x-admin.card>
                <p class="ad-muted">{{ __('admin.profile_photos.empty') }}</p>
            </x-admin.card>
        @endforelse

        {{ $members->links() }}
    </div>
</div>
