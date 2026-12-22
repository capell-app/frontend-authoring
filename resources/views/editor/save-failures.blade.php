{{-- Save failures: when a request from the editor field fails before the component can answer (expired session, server error, no connection), say so in the shell and keep the edit. Plain script, included by region.blade.php; the messages come from the notice element's data-messages. Only this component's requests are handled. --}}
<script>
    (function () {
        var notice = document.querySelector('[data-capell-authoring-save-failure]');

        if (!notice) return;

        var component = 'capell-frontend-authoring.edit-region-field';
        var messages = {};

        try {
            messages = JSON.parse(notice.dataset.messages || '{}');
        } catch (error) {
            messages = {};
        }

        // An HTTP error response. A browser that cannot reach the server never gets here: Livewire calls onFailure.
        function kindFor(status) {
            if (status === 419 || status === 401) return 'session_expired';
            if (status === 403) return 'forbidden';

            return status >= 500 ? 'server_error' : 'rejected';
        }

        function show(kind) {
            var message = messages[kind];

            if (!message) return false;

            notice.textContent = message;
            notice.removeAttribute('hidden');

            return true;
        }

        function hide() {
            notice.textContent = '';
            notice.setAttribute('hidden', '');
        }

        function install() {
            window.Livewire.interceptMessage(function (context) {
                if (context.message.component.name !== component) return;

                context.onSuccess(hide);

                context.onFailure(function () {
                    show('unreachable');
                });

                context.onError(function (failure) {
                    var status = failure.response && failure.response.status;

                    // Without this Livewire asks to reload the page, which would throw the edit away.
                    if (show(kindFor(status))) failure.preventDefault();
                });
            });
        }

        if (window.Livewire && window.Livewire.interceptMessage) {
            install();
        } else {
            document.addEventListener('livewire:init', install);
        }
    })();
</script>
