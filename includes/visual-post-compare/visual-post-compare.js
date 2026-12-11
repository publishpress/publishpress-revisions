(function () {
	'use strict';

	const config = window.VisualPostCompare;
	if (!config || !window.wp) {
		return;
	}

	const { editor, element, i18n, plugins } = wp;
	const { PluginDocumentSettingPanel } = editor;
	const { createElement: el, Fragment, useEffect, useState } = element;
	const { __, sprintf } = i18n;

	function ComparisonSidebar({ sidebar }) {
		const posts = Array.isArray(sidebar.posts) ? sidebar.posts : [];

		return el(
			PluginDocumentSettingPanel,
			{
				name: sidebar.key,
				title: sidebar.label,
				className: 'visual-post-compare-panel visual-post-compare-panel--' + sidebar.key,
			},
			posts.length
				? el(
					'div',
					{ className: 'visual-post-compare-panel__links' },
					posts.map((post) =>
						el(
							'div',
							{
								key: post.id,
								className: 'visual-post-compare-panel__link-row',
							},
							post.authorAvatar
								? el('img', {
									src: post.authorAvatar,
									alt: '',
									title: post.author || '',
									className: 'visual-post-compare-panel__avatar',
								})
								: null,
							el(
								'a',
								{
									href: post.url,
									target: '_blank',
									rel: 'noopener noreferrer',
									title: (config.debugMode) ? 'ID: ' + post.id : '',
									className: 'visual-post-compare-panel__link',
								},
								post.postDate
							)
						)
					)
				)
				: el('p', null, __('No comparison posts.', 'visual-post-compare'))
		);
	}

	function getPanelName(sidebarKey) {
		return 'visual-post-compare/' + sidebarKey;
	}

	function getHeaderSettings() {
		for (const selector of ['.edit-post-header__settings', '.editor-header__settings']) {
			const headerSettings = document.querySelector(selector);

			if (headerSettings) {
				return headerSettings;
			}
		}

		return null;
	}

	function openComparisonSidebar(sidebarKey) {
		if (!sidebarKey || !wp.data || !wp.data.dispatch) {
			return;
		}

		const editPostDispatch = wp.data.dispatch('core/edit-post');
		const editorDispatch = wp.data.dispatch('core/editor');
		const editorSelect = (wp.data.select) ? wp.data.select('core/editor') : null;
		const panelName = getPanelName(sidebarKey);

		if (editPostDispatch && typeof editPostDispatch.openGeneralSidebar === 'function') {
			editPostDispatch.openGeneralSidebar('edit-post/document');
		}

		if (editorDispatch && typeof editorDispatch.toggleEditorPanelOpened === 'function') {
			const isPanelOpen = !!(editorSelect && typeof editorSelect.isEditorPanelOpened === 'function' && editorSelect.isEditorPanelOpened(panelName));

			if (!isPanelOpen) {
				editorDispatch.toggleEditorPanelOpened(panelName);
			}
		}

		window.setTimeout(function () {
			const sidebarPanel = document.querySelector('.visual-post-compare-panel--' + sidebarKey);

			if (sidebarPanel && typeof sidebarPanel.scrollIntoView === 'function') {
				try {
					sidebarPanel.scrollIntoView({
						behavior: 'smooth',
						block: 'nearest',
					});
				} catch (error) {
					sidebarPanel.scrollIntoView();
				}
			}
		}, 150);
	}

	function createToolbarButton(buttonConfig) {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'components-button visual-post-compare-toolbar__button visual-post-compare-toolbar__button--' + buttonConfig.key;
		button.setAttribute('aria-label', buttonConfig.title);
		button.title = buttonConfig.title;
		button.addEventListener('click', function (event) {
			event.preventDefault();

			openComparisonSidebar(buttonConfig.sidebarKey);
		});

		const icon = document.createElement('span');
		icon.className = 'dashicons ' + buttonConfig.iconClass + ' visual-post-compare-toolbar__icon';
		icon.setAttribute('aria-hidden', 'true');
		button.appendChild(icon);

		if (buttonConfig.count) {
			const count = document.createElement('span');
			count.className = 'visual-post-compare-toolbar__count';
			count.textContent = String(buttonConfig.count);
			count.setAttribute('aria-hidden', 'true');
			button.appendChild(count);
		}

		const screenReaderLabel = document.createElement('span');
		screenReaderLabel.className = 'screen-reader-text';
		screenReaderLabel.textContent = buttonConfig.label;
		button.appendChild(screenReaderLabel);

		return button;
	}

	function ToolbarButtons({ sidebars }) {
		useEffect(() => {
			const icons = {
				'compare-past-revision': 'dashicons-backup',
				'compare-pending-revision': 'dashicons-edit',
				'compare-future-revision': 'dashicons-clock',
			};
			const toolbar = document.createElement('div');
			toolbar.className = 'visual-post-compare-toolbar';

			sidebars.forEach((sidebar) => {
				if (!icons[sidebar.key] || !Array.isArray(sidebar.posts) || !sidebar.posts.length) {
					return;
				}

				toolbar.appendChild(createToolbarButton({
					key: sidebar.key,
					sidebarKey: sidebar.key,
					label: sidebar.label,
					/* translators: 1: Revision section name. 2: Number of revisions. */
					title: sprintf(__('Open %1$s (%2$d)', 'revisionary'), sidebar.label, sidebar.posts.length),
					iconClass: icons[sidebar.key],
					count: sidebar.posts.length,
				}));
			});

			if (!toolbar.childElementCount) {
				return;
			}

			const mount = () => {
				const header = getHeaderSettings();
				if (header && toolbar.parentNode !== header) {
					header.insertBefore(toolbar, header.firstChild);
				}
			};
			mount();
			const observer = new MutationObserver(mount);
			observer.observe(document.body, { childList: true, subtree: true });

			return () => {
				observer.disconnect();
				toolbar.remove();
			};
		}, [sidebars]);

		return null;
	}

	function ComparisonPanels() {
		const [sidebars, setSidebars] = useState(Array.isArray(config.comparisonSidebars) ? config.comparisonSidebars : []);
		useEffect(() => {
			let active = true;
			let pending = false;
			let queued = false;
			let postId = config.currentPostId;
			const editorState = () => wp.data.select('core/editor');
			let saving = !!editorState()?.isSavingPost();
			const refresh = () => {
				if (!active || document.hidden || !postId || !config.sidebarsRestPath) return;
				if (pending) { queued = true; return; }
				pending = true;
				const requestedPostId = postId;
				wp.apiFetch({ path: config.sidebarsRestPath + '?post_id=' + encodeURIComponent(requestedPostId) })
					.then((result) => {
						if (active && requestedPostId === postId && Array.isArray(result)) setSidebars(result);
					})
					.catch(() => {})
					.finally(() => {
						pending = false;
						if (active && queued) { queued = false; refresh(); }
					});
			};
			const unsubscribe = wp.data.subscribe(() => {
				const state = editorState();
				const nextId = state?.getCurrentPostId() || config.currentPostId;
				const nextSaving = !!state?.isSavingPost();
				const changedPost = nextId !== postId;
				const saved = saving && !nextSaving;
				postId = nextId;
				saving = nextSaving;
				if (changedPost || saved) refresh();
			});
			window.addEventListener('focus', refresh);
			window.addEventListener('revisionary:revision-created', refresh);
			document.addEventListener('visibilitychange', refresh);
			// Revisions may be submitted or scheduled in another editor window.
			const timer = window.setInterval(() => { if (!saving) refresh(); }, 30000);
			refresh();
			return () => {
				active = false;
				unsubscribe();
				window.clearInterval(timer);
				window.removeEventListener('focus', refresh);
				window.removeEventListener('revisionary:revision-created', refresh);
				document.removeEventListener('visibilitychange', refresh);
			};
		}, []);
		return el(
			Fragment,
			null,
			sidebars.filter((sidebar) => Array.isArray(sidebar.posts) && sidebar.posts.length).map((sidebar) => el(ComparisonSidebar, { key: sidebar.key, sidebar })),
			el(ToolbarButtons, { sidebars })
		);
	}

	plugins.registerPlugin('visual-post-compare', { render: ComparisonPanels });
})();
