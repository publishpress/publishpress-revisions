jQuery(document).ready(function ($) {

    var $optionsPanel = $('#ppr-tab-revisions');
    var $optionsLinks = $optionsPanel.find('[data-rvy-option-subtab]');
    var $subtabInput = $('input[name="ppr_subtab"]');

    $optionsLinks.on('click keydown', function (e) {
        if (e.type === 'keydown' && e.key !== ' ') {
            return;
        }

        e.preventDefault();
        var $link = $(this);
        $optionsLinks.removeAttr('aria-current').parent().removeClass('active');
        $link.attr('aria-current', 'true').parent().addClass('active');
        $optionsPanel.find('.rvy-options-subpanel').hide();
        $optionsPanel.find($link.attr('href')).show();
        $subtabInput.val($link.data('rvy-option-subtab'));
    });

    // Tabs
    var $tabsWrapper = $('#publishpress-revisions-settings-tabs');
    $tabsWrapper.find('li').click(function (e) {
        e.preventDefault();
        $tabsWrapper.children('li').filter('.nav-tab-active').removeClass('nav-tab-active');
        var $link = $(this).children('a').first();
        var panel = $link.attr('href');
        var subtab = $link.data('rvy-subtab');
        var $active = subtab ? $tabsWrapper.children('li').not(this).has('a[href="' + panel + '"]').first() : $(this);
        $active.addClass('nav-tab-active');
        $tabsWrapper.find('a').removeAttr('aria-current');
        $active.children('a').first().attr('aria-current', 'true');

        $('table[id^="ppr-"]').hide();
        $(panel).show();
        $('input[name="ppr_tab"]').val(panel);
        if (panel === '#ppr-tab-revisions') {
            $subtabInput.val($optionsLinks.filter('[aria-current="true"]').data('rvy-option-subtab'));
        } else if (panel === '#ppr-tab-working_copy') {
            $subtabInput.val($(panel).find('.rvy-option-section-tabs a[aria-current="true"]').attr('class'));
        } else {
            $subtabInput.val('');
        }
        if (subtab) {
            $(panel).find('.rvy-option-section-tabs a.' + subtab).trigger('click');
        }
    });

    if ($optionsPanel.is(':visible')) {
        $subtabInput.val($optionsLinks.filter('[aria-current="true"]').data('rvy-option-subtab'));
    }

    // Measure the actual row so the shortcut adapts to translated labels and sidebar widths.
    var $promo = $tabsWrapper.children('.rvy-notifications-promo-tab');
    if ($promo.length) {
        var $firstTab = $tabsWrapper.children('li').first();
        var fitPromo = function () {
            $promo.removeClass('rvy-notifications-promo-wrapped');
            if ($promo[0].getBoundingClientRect().top > $firstTab[0].getBoundingClientRect().top + 1) {
                $promo.addClass('rvy-notifications-promo-wrapped');
            }
        };

        fitPromo();
        $(window).on('resize load', fitPromo);
        if (window.ResizeObserver) {
            new ResizeObserver(fitPromo).observe($tabsWrapper[0]);
        }
    }
});
