<div class="modal fade" id="sync-languages-modal" tabindex="-1" aria-labelledby="syncLanguagesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0">
                <h3 class="mb-0 d-flex align-items-center gap-2">
                    <i class="fi fi-sr-refresh text-info d-flex"></i>
                    {{ translate('Sync all keys') }}
                </h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="bg-info bg-opacity-10 fs-12 px-12 py-10 text-dark rounded d-flex gap-2 align-items-start">
                    <i class="fi fi-sr-info text-info mt-1"></i>
                    <span>
                        {{ translate('Every key used in the system is added to the base language file.') }}
                        {{ translate('Every base key is then added to each language as untranslated.') }}
                        {{ translate('Existing translations and keys are kept.') }}
                    </span>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ translate('Cancel') }}</button>
                <button type="button" class="btn btn-info" id="sync-languages-confirm">
                    <i class="fi fi-sr-refresh"></i>
                    {{ translate('Sync Now') }}
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade language-complete-modal" id="syncing-languages-modal" data-backdrop="static"
     data-keyboard="false" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body text-center">
                <div class="py-5 px-sm-2">
                    <div class="mb-4">
                        <div class="spinner-border text-info" style="width: 3rem; height: 3rem;" role="status"><span class="visually-hidden">{{ translate('Loading') }}</span></div>
                    </div>
                    <h4 class="mb-2">{{ translate('Syncing languages...') }}</h4>
                    <p class="mb-0">{{ translate('Please do not close the browser or this page') }}</p>
                </div>
            </div>
        </div>
    </div>
</div>

<span id="get-sync-languages-route-and-text"
      data-route="{{ route('admin.settings.system-setup.language.sync-system-keys') }}"
      data-progress-route="{{ route('admin.settings.system-setup.language.bulk-progress', ['task' => 'sync', 'lang' => 'all']) }}"
      data-stalled-text="{{ translate('Syncing stopped unexpectedly. Please try again.') }}">
</span>
