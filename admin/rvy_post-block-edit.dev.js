/**
* Block Editor Modifications
*
* Copyright 2026, PublishPress
*/

jQuery(document).ready( function($) {

	// Announce workflow progress and results to screen readers (WCAG 4.1.3)
	var rvySpeak = function(msg) {
		if (msg && window.wp && wp.a11y && wp.a11y.speak) {
			wp.a11y.speak($('<div>').html(msg).text());
		}
	};
	// Add links for Pending and / or Scheduled Revisions diff screens
	if (rvyObjEdit.scheduledRevisionsURL || rvyObjEdit.pendingRevisionsURL) {
		var RvyPendingRevPanel = function() {
			var ediv = 'div.edit-post-sidebar ';

			if (rvyObjEdit.scheduledRevisionsURL && !$(ediv + 'div.edit-post-last-revision__panel a.rvy-scheduled-revisions').length ) {
				var sclone = $('div.edit-post-last-revision__panel a:first').clone().addClass('rvy-scheduled-revisions').attr('href', rvyObjEdit.scheduledRevisionsURL).html(rvyObjEdit.scheduledRevisionsCaption).show();
				$(ediv + 'div.edit-post-last-revision__panel a:last').after(sclone);
			}

			if (rvyObjEdit.pendingRevisionsURL && !$(ediv + 'div.edit-post-last-revision__panel a.rvy-pending-revisions').length ) {
				var pclone = $('div.edit-post-last-revision__panel a:first').clone().addClass('rvy-pending-revisions').attr('href', rvyObjEdit.pendingRevisionsURL).html(rvyObjEdit.pendingRevisionsCaption).show();
				$(ediv + 'div.edit-post-last-revision__panel a:last').after(pclone);
			}

			$('div.edit-post-last-revision__panel').css('height', 'inherit');
		}
		setInterval(RvyPendingRevPanel, 200);
	}

	var rvyIsPublished = false;

	var RvyIsNativeRevisionComparison = function() {
		return !!document.querySelector('.editor-revisions-header');
	};

	var initialSaveCompleted = !rvyObjEdit.waitForInitialSave;
	var manualSaveInProgress = false;

	if (!initialSaveCompleted) {
		var unsubscribeInitialSave = wp.data.subscribe(function() {
			var editor = wp.data.select('core/editor');

			if (editor.isSavingPost()) {
				manualSaveInProgress = !editor.isAutosavingPost();
				return;
			}

			if (!manualSaveInProgress) {
				return;
			}

			manualSaveInProgress = false;

			if (editor.didPostSaveRequestSucceed()
				&& editor.getCurrentPostId() === Number(rvyObjEdit.postID)
				&& editor.getCurrentPostAttribute('status') !== 'auto-draft') {
				initialSaveCompleted = true;
				unsubscribeInitialSave();
			}
		}, 'core/editor');
	}

	var RvySubmissionUI = function() {
		if (RvyIsNativeRevisionComparison()) {
			$('div.rvy-creation-ui').remove();
			return;
		}

		var sidebar = $('.editor-sidebar__panel, .edit-post-sidebar');
		sidebar.find('.editor-post-revisions, .editor-post-summary .dataforms-layouts-panel__field-trigger:has(a[href*="revision.php?revision="])').each(function() {
			var indicator = $(this);
			var row = indicator.closest('.dataforms-layouts-panel__field-dropdown-anchor, .editor-post-panel__row, .components-panel__row');
			(row.length ? row : indicator).hide();
		});

		// Keep the plugin's scheduled and pending links in older versions of the sidebar.
		sidebar.find('.editor-post-last-revision__title:not(.rvy-scheduled-revisions, .rvy-pending-revisions)').each(function() {
			var link = $(this);
			var panel = link.closest('.edit-post-last-revision__panel');
			if (panel.length && !rvyObjEdit.scheduledRevisionsURL && !rvyObjEdit.pendingRevisionsURL) {
				var row = panel.closest('.editor-post-panel__row, .components-panel__row');
				(row.length ? row : panel).hide();
			} else {
				link.hide();
			}
		});

		if (!initialSaveCompleted) {
			return;
		}

		if (rvyObjEdit.waitForInitialSave && !rvyObjEdit.allowUnpublished
			&& !rvyObjEdit.eligibleSavedStatuses.includes(wp.data.select('core/editor').getCurrentPostAttribute('status'))) {
			return;
		}

		var trashButton = $('.editor-sidebar__panel button.editor-post-trash, .edit-post-sidebar button.editor-post-trash').first();
		var creationUI = $('#rvy-creation-ui');

		if (creationUI.length && trashButton.length && creationUI.next()[0] !== trashButton[0]) {
			creationUI.insertBefore(trashButton);
		}

		if (rvyObjEdit.ajaxurl && !creationUI.length && !$('button.revision-approve').length) {
			var style = (rvyObjEdit.actionCaption == '') ? ' style="display:none"' : '';

			if (rvyObjEdit.newRevisionDirectLink) {
				var html = '<div id="rvy-creation-ui" class="rvy-creation-ui"><a tabindex="-1" href="' + rvyObjEdit.newRevisionDirectLink + '" class="revision-approve revision-create" target="_blank" title="'
				+ rvyObjEdit.actionTitle + '"' + style + '><button type="button" class="components-button revision-approve revision-create is-primary ppr-purple-button"' + style + '>'
				+ rvyObjEdit.actionCaption + '</button></a>';
			} else {
				var html = '<div id="rvy-creation-ui" class="rvy-creation-ui"><a tabindex="-1" href="javascript:void(0)" class="revision-approve revision-create" title="'
				+ rvyObjEdit.actionTitle + '"' + style + '><button type="button" class="components-button revision-approve revision-create is-primary ppr-purple-button"' + style + '>'
				+ rvyObjEdit.actionCaption + '</button></a>';
			}

			html += '<div class="revision-approve revision-created revision-created-buttons">';
			
			html = html + '<a tabindex="-1" href="javascript:void(0)" class="revision-approve revision-edit components-button is-secondary ppr-purple-button" target="pp_revisions_copy">'
			+ '<button type="button" class="revision-approve revision-created revision-edit ppr-clear-button" style="display: none">'
			+ rvyObjEdit.completedEditLinkCaption + '</button>'
			+ '</a>'
			+ '</div>'

			if (rvyObjEdit.scheduleCaption) {
				let postStatus = wp.data.select('core/editor').getCurrentPostAttribute('status');
				var publishedStatuses = Object.keys(rvyObjEdit.publishedStatuses).map(function (key) { return rvyObjEdit.publishedStatuses[key]; });
				rvyIsPublished = publishedStatuses.indexOf(postStatus) >= 0;

				if (rvyIsPublished) {
					html += '<a tabindex="-1" href="javascript:void(0)" style="display: none" class="revision-approve revision-schedule" title="'
					+ rvyObjEdit.scheduleTitle + '"><button type="button" class="components-button revision-approve revision-schedule is-primary ppr-purple-button">'
					+ rvyObjEdit.scheduleCaption + '</button></a>'

					+ '<div class="revision-approve revision-scheduled" style="display: none">'
					+ '<span class="revision-approve revision-scheduled">'
					+ rvyObjEdit.scheduledCaption + '</span> ';

					if (rvyObjEdit.scheduledLinkCaption) {
						html += '<a tabindex="-1" href="javascript:void(0)" class="revision-preview" target="pp_revisions_copy">'
						+ '<button type="button" class="revision-approve revision-preview components-button is-secondary ppr-purple-button">'
						+ rvyObjEdit.scheduledLinkCaption + '</button></a>';
					}

					html += '<a tabindex="-1" href="javascript:void(0)" class="revision-edit" target="pp_revisions_copy">'
					+ '<button type="button" class="revision-approve revision-preview components-button is-secondary ppr-purple-button">'
					+ rvyObjEdit.scheduledEditLinkCaption + '</button></a>'
					
					+ '</div>';
				}
			}

			html += '</div>';

			if (trashButton.length) {
				trashButton.before(html);
			} else {
				var elem = $('div.editor-post-schedule__panel-dropdown').closest('div.editor-post-panel__row');

				if (!elem.length) {
					elem = $('div.edit-post-post-schedule');
				}

				// WordPress 7.2 renders Date in the post summary instead of a scheduling panel.
				if (!elem.length) {
					elem = $('.editor-post-summary');
				}

				elem.first().after(html);
			}

			if (rvyCreationDisabled) {
				$('button.revision-approve').prop('disabled', 'disabled');
				$('button.revision-schedule').prop('disabled', 'disabled');
				$('a.revision-approve').attr('title', rvyObjEdit.actionDisabledTitle);
				$('a.revision-schedule').attr('title', rvyObjEdit.scheduleDisabledTitle);
			} else {
				$('button.revision-approve:not([aria-busy="true"])').prop('disabled', false);
				$('button.revision-schedule:not([aria-busy="true"])').prop('disabled', false);
				$('a.revision-approve').attr('title', rvyObjEdit.actionTitle);
				$('a.revision-schedule').attr('title', rvyObjEdit.scheduleTitle);
			}

			RvyRefreshScheduleButton();
		}
	}
	var RvyUIInterval = setInterval(RvySubmissionUI, 200);

	function RvyGetRandomInt(max) {
		return Math.floor(Math.random() * max);
	}

	var rvyCreationDisabled = false;

	$(document).on('click', 'div.postbox-container,div.acf-postbox', function() {
		rvyCreationDisabled = true;
		$('button.revision-approve').prop('disabled', 'disabled');
		$('button.revision-schedule').prop('disabled', 'disabled');
		$('a.revision-approve').attr('title', rvyObjEdit.actionDisabledTitle);
		$('a.revision-schedule').attr('title', rvyObjEdit.scheduleDisabledTitle);
	});

	var intSaveWatch = setInterval(() => {
		if (wp.data.select('core/editor').isSavingPost()) {
			rvyCreationDisabled = false;
			$('button.revision-approve:not([aria-busy="true"])').prop('disabled', false);
			$('button.revision-schedule:not([aria-busy="true"])').prop('disabled', false);
			$('a.revision-approve').attr('title', rvyObjEdit.actionTitle);
			$('a.revision-schedule').attr('title', rvyObjEdit.scheduleTitle);
		}
	}, 5000);

	$(document).on('click', 'button.editor-post-publish-button,button.editor-post-save-draft', function() {
		setInterval(() => {
			rvyCreationDisabled = false;
			$('button.revision-approve:not([aria-busy="true"])').prop('disabled', false);
			$('button.revision-schedule:not([aria-busy="true"])').prop('disabled', false);
			$('a.revision-approve').attr('title', rvyObjEdit.actionTitle);
			$('a.revision-schedule').attr('title', rvyObjEdit.scheduleTitle);
		}, 2000);
	});

	var rvyCreationInProgress = false;

	$(document).on('click', 'button.revision-create, button.revision-schedule', function() {
		var button = $(this);
		var doSchedule = button.hasClass('revision-schedule');
		if (rvyCreationInProgress || button.prop('disabled')
			|| (!doSchedule && button.closest('a').attr('href') !== 'javascript:void(0)')) {
			return;
		}

		rvyCreationInProgress = true;
		var originalCaption = button.html();
		button.prop('disabled', true).attr('aria-busy', 'true').html(rvyObjEdit.creatingCaption);
		var container = button.closest('.rvy-creation-ui');
		container.find('.rvy-creation-error').remove();
		rvySpeak(rvyObjEdit.creatingCaption);

		var finish = function() {
			button.html(originalCaption).removeAttr('aria-busy').prop('disabled', rvyCreationDisabled);
			rvyCreationInProgress = false;
		};

		var showError = function() {
			finish();
			$('<div class="rvy-creation-error" role="alert"></div>').html(rvyObjEdit.errorCaption).appendTo(container);
			rvySpeak(rvyObjEdit.errorCaption);
		};

		var continueAfterSave = function() {
			doSchedule ? rvyScheduleRevision(finish, showError) : rvyCreateCopy(finish, showError);
		};

		if (!wp.data.select('core/editor').isEditedPostDirty()) {
			continueAfterSave();
			return;
		}

		var autosaveRequest = wp.data.dispatch('core/editor').autosave();
		if (autosaveRequest && typeof autosaveRequest.then === 'function') {
			autosaveRequest.then(continueAfterSave).catch(showError);
			return;
		}

		var autosaveStarted = false;
		var unsubscribe = wp.data.subscribe(function() {
			var isAutosaving = wp.data.select('core/editor').isAutosavingPost();
			if (isAutosaving) {
				autosaveStarted = true;
			} else if (autosaveStarted) {
				unsubscribe();
				continueAfterSave();
			}
		});
	});

	function rvyCreateCopy(finish, showError) {
		var revisionaryCreateDone = function () {
			$('.revision-create').hide();
			finish();

			if (rvyObjEdit.completedURL) {
				$('button.revision-created a.revision-preview').attr('href', rvyObjEdit.completedURL);
			} else {
				$('button.revision-created a.revision-preview').hide();
			}

			$('div.revision-created-buttons a.revision-edit').attr('href', rvyObjEdit.completedEditURL);
			$('.revision-created').show();
			window.dispatchEvent(new CustomEvent('revisionary:revision-created'));
			rvySpeak(rvyObjEdit.completedCaption || rvyObjEdit.completedEditLinkCaption);
		}

		var data = {'rvy_ajax_field': 'create_revision', 'rvy_ajax_value': wp.data.select('core/editor').getCurrentPostId(), 'rvy_date_selection': RvyTimeSelection, '_rvynonce': rvyObjEdit.createRevisionNonce};

		$.ajax({
			url: rvyObjEdit.ajaxurl,
			data: data,
			dataType: "html",
			success: revisionaryCreateDone,
			error: showError
		});
	}

	function rvyScheduleRevision(finish, showError) {
		var revisionaryScheduleDone = function () {
			$('button.revision-schedule').hide();
			finish();
			$('div.revision-scheduled').show();
			rvySpeak(rvyObjEdit.scheduledCaption);

			$('div.revision-scheduled a.revision-preview').attr('href', rvyObjEdit.scheduledURL);
			$('div.revision-scheduled a.revision-edit').attr('href', rvyObjEdit.scheduledEditURL);

			wp.data.dispatch('core/editor').editPost({date: wp.data.select('core/editor').getCurrentPostAttribute('date')});
		}

		var data = {'rvy_ajax_field': 'create_scheduled_revision', 'rvy_ajax_value': wp.data.select('core/editor').getCurrentPostId(), 'rvy_date_selection': RvyTimeSelection, '_rvynonce': rvyObjEdit.createScheduledRevisionNonce};

		$.ajax({
			url: rvyObjEdit.ajaxurl,
			data: data,
			dataType: "html",
			success: revisionaryScheduleDone,
			error: showError
		});
	}

	/**
	 *  If date is set to future, change Publish button caption to "Schedule Revision",
	 *  Then set a self-interval to refresh that status once the selected date is no longer future.
	 *
	 *  If the selected date is already past, change Publish button back to "Update"
	 */
	var RvySelectedFutureDate = false;
	var RvyTimeSelection = '';

	var RvyRefreshScheduleButton = function() {
		if (rvyCreationInProgress) {
			return;
		}

		var selectedDateHTML = $('button.edit-post-post-schedule__toggle').html();

		if (! /\d/.test(selectedDateHTML) || !rvyIsPublished) {

			selectedDateHTML = $('button.editor-post-schedule__dialog-toggle').html();

			if (! /\d/.test(selectedDateHTML) || !rvyIsPublished) {
				RvyTimeSelection = '';
				$('.rvy-creation-ui .revision-schedule').hide();
				$('.rvy-creation-ui .revision-scheduled').hide();
				$('.rvy-creation-ui .revision-created').hide();
				$('.rvy-creation-ui .revision-create').show();
				return;
			}
		}

		selectedDateHTML = wp.data.select('core/editor').getEditedPostAttribute('date');
		var selectedDate = new Date( selectedDateHTML );

		var currentDate = new Date();

		RvyTimeSelection = selectedDate.getTime() - ((currentDate.getTimezoneOffset() * 60 - rvyObjEdit.timezoneOffset) * 1000);

		var tdiff = RvyTimeSelection - currentDate.getTime();

		RvyTimeSelection = RvyTimeSelection / 1000; // pass seconds to server

		if (tdiff > 120000) {
			RvySelectedFutureDate = true;

			$('.rvy-creation-ui .revision-create').hide();
			$('.rvy-creation-ui .revision-created').hide();
			$('.rvy-creation-ui .revision-scheduled').hide();
			$('.rvy-creation-ui .revision-schedule').show();

		} else {
			$('.rvy-creation-ui .revision-schedule').hide();
			$('.rvy-creation-ui .revision-scheduled').hide();
			$('.rvy-creation-ui .revision-created').hide();
			$('.rvy-creation-ui .revision-create').show();

			if ( tdiff <= 0 ) {
				if ( RvySelectedFutureDate ) { // If button isn't already recaptioned, don't mess with it or even query for it
					RvyTimeSelection = '';
				}
			}
		}
	}

	/**
	 *  Detect date selection by display, then closure of popup dialog
	 */
	var RvyDetectPublishOptionsDivClosureInterval = false;
	var RvyDetectPublishOptionsDiv = function() {
		if ( $('div.edit-post-post-schedule__dialog').length ) {
			clearInterval( RvyDetectPublishOptionsDivInterval );

			var RvyDetectPublishOptionsClosure = function() {
				if ( ! $('div.edit-post-post-schedule__dialog').length ) {
					clearInterval(RvyDetectPublishOptionsDivClosureInterval);
					RvyDetectPublishOptionsDivInterval = setInterval(RvyDetectPublishOptionsDiv, 500);

					RvyRefreshScheduleButton();
				}
			}
			RvyDetectPublishOptionsDivClosureInterval = setInterval(RvyDetectPublishOptionsClosure, 200);
		}

		if ( $('div.editor-post-schedule__dialog').length ) {
			clearInterval( RvyDetectPublishOptionsDivInterval );

			var RvyDetectPublishOptionsClosure = function() {
				if ( ! $('div.editor-post-schedule__dialog').length ) {
					clearInterval(RvyDetectPublishOptionsDivClosureInterval);
					RvyDetectPublishOptionsDivInterval = setInterval(RvyDetectPublishOptionsDiv, 500);

					RvyRefreshScheduleButton();
				}
			}
			RvyDetectPublishOptionsDivClosureInterval = setInterval(RvyDetectPublishOptionsClosure, 200);
		}
	}

    var RvyDetectPublishOptionsDivInterval = setInterval(RvyDetectPublishOptionsDiv, 500);
});
