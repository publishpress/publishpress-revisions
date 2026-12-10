jQuery(function ($) {
    const $panel = $('#rvy-disabled-terms');
    if (!$panel.length) {
        return;
    }

    const $taxonomy = $('#rvy-term-taxonomy');
    const $terms = $('#rvy-term-picker');
    const $add = $('#rvy-add-disabled-terms');
    const $groups = $panel.find('.rvy-disabled-term-group');
    const $empty = $('#rvy-disabled-terms-empty');
    const $save = $('#rvy-disabled-terms-save');
    const hasSelect2 = typeof $.fn.select2 === 'function';
    let listChanged = false;
    const $pickerRow = $('#rvy-term-picker-row');
    const $status = $('#rvy-term-picker-status');
    const $retry = $('#rvy-term-picker-retry');
    let choices = {};
    let activeRequest;
    let requestId = 0;

    function updateControls() {
        const hasSelection = Boolean(($terms.val() || []).length);
        $add.prop({ hidden: !hasSelection, disabled: !hasSelection });
        $groups.each(function () {
            this.hidden = !$(this).find('.rvy-disabled-term-entry').length;
        });
        const hasDisabledTerms = $groups.find('.rvy-disabled-term-entry').length > 0;
        $save.prop('hidden', !listChanged);
        $empty.prop('hidden', hasDisabledTerms);
    }

    if (hasSelect2) {
        $taxonomy.select2({ width: 'style' });
    }

    function refreshTerms() {
        const taxonomy = $taxonomy.val();
        const excluded = new Set();
        $groups.find('.rvy-disabled-term-entry').each(function () {
            if (this.dataset.taxonomy === taxonomy) {
                excluded.add(this.dataset.term);
            }
        });

        if (hasSelect2 && $terms.hasClass('select2-hidden-accessible')) {
            $terms.select2('destroy');
        }

        $terms.empty();
        Object.entries(choices).forEach(function ([id, name]) {
            if (!excluded.has(id)) {
                $terms.append(new Option(name, id));
            }
        });
        $terms.prop('disabled', !$terms.children().length);
        if (hasSelect2) {
            $terms.select2({ width: '100%', placeholder: $terms.attr('data-placeholder') });
        }
        updateControls();
    }

    function loadTerms() {
        const taxonomy = $taxonomy.val();
        const id = ++requestId;
        if (activeRequest) {
            activeRequest.abort();
        }

        choices = {};
        $pickerRow.prop('hidden', !taxonomy);
        $retry.prop('hidden', true);
        $status.text(taxonomy ? $panel.attr('data-loading') : '').prop('hidden', !taxonomy);
        refreshTerms();
        if (!taxonomy) {
            return;
        }

        activeRequest = $.post(window.ajaxurl, {
            action: 'rvy_disabled_term_choices',
            nonce: $panel.attr('data-nonce'),
            taxonomy: taxonomy
        }).done(function (response) {
            if (id !== requestId) {
                return;
            }
            if (!response || !response.success || !response.data) {
                showLoadError();
                return;
            }

            choices = response.data;
            refreshTerms();
            const hasChoices = !$terms.prop('disabled');
            $status.text(hasChoices ? '' : $panel.attr('data-empty')).prop('hidden', hasChoices);
            if (hasChoices) {
                $terms.next('.select2').find('.select2-selection').trigger('focus');
            }
        }).fail(function () {
            if (id === requestId) {
                showLoadError();
            }
        });
    }

    function showLoadError() {
        $status.text($panel.attr('data-error')).prop('hidden', false);
        $retry.prop('hidden', false);
    }

    $taxonomy.on('change', loadTerms);
    $taxonomy.on('select2:select', function () {
        $taxonomy.select2('close');
    });
    $retry.on('click', loadTerms);
    $terms.on('change', updateControls);
    $terms.on('select2:select', function () {
        $terms.select2('close');
    });

    function syncResetRows() {
        $groups.each(function () {
            const $list = $(this).children('ul');
            $list.children('.rvy-disabled-term-reset-row').remove();
            if (!$list.children('.rvy-disabled-term-entry').length) {
                return;
            }

            $('<li>', { class: 'rvy-disabled-term-reset-row' })
                .append($('<button>', {
                    type: 'button',
                    class: 'button-link button-link-delete rvy-reset-disabled-terms',
                    'aria-label': $panel.attr('data-reset-label')
                }).append($('<span>', { 'aria-hidden': 'true', text: '×' })))
                .append($('<span>').text($panel.attr('data-reset-label')))
                .appendTo($list);
        });
    }

    function addSelectedTerms() {
        const taxonomy = $taxonomy.val();
        const $list = $groups.filter(function () {
            return this.dataset.taxonomy === taxonomy;
        }).children('ul');
        $terms.find(':selected').each(function () {
            listChanged = true;
            const id = this.value;
            $('<li>').attr({ class: 'rvy-disabled-term-entry', 'data-taxonomy': taxonomy, 'data-term': id })
                .append($('<button>', {
                    type: 'button',
                    class: 'button-link button-link-delete rvy-remove-disabled-term',
                    'aria-label': $panel.attr('data-remove-label')
                }).append($('<span>', { 'aria-hidden': 'true', text: '×' })))
                .append($('<span>').text(this.text))
                .append($('<input>', { type: 'hidden', form: 'rvy-settings-form', name: 'revision_excluded_terms[' + taxonomy + '][]', value: id }))
                .appendTo($list);
        });
        syncResetRows();
    }

    $add.on('click', function () {
        addSelectedTerms();
        refreshTerms();
        $terms.next('.select2').find('.select2-selection').trigger('focus');
    });

    $('#rvy-settings-form').on('submit', addSelectedTerms);

    $panel.on('click', '.rvy-remove-disabled-term', function () {
        const $row = $(this).closest('li');
        const $next = $row.nextAll('.rvy-disabled-term-entry').first().find('button');
        $row.remove();
        listChanged = true;
        syncResetRows();
        refreshTerms();
        ($next.length ? $next : $taxonomy).trigger('focus');
    });

    $panel.on('click', '.rvy-reset-disabled-terms', function () {
        const $group = $(this).closest('.rvy-disabled-term-group');
        $group.find('.rvy-disabled-term-entry').remove();
        listChanged = true;
        syncResetRows();
        refreshTerms();
        $taxonomy.trigger('focus');
    });

    syncResetRows();
    loadTerms();
});
