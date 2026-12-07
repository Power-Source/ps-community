define([
	'scripts/upfront/element-settings/settings',
	'scripts/upfront/element-settings/root-settings-panel',
	'scripts/upfront/preset-settings/util',
	'text!' + Upfront.data.community_upfront.style_template
], function (ElementSettings, RootSettingsPanel, PresetUtil, styleTpl) {
	var data = Upfront.data.community_upfront, l10n = Upfront.Settings.l10n.community_upfront;
	function notice(message, error) {
		return '<p role="' + (error ? 'alert' : 'status') + '">' + _.escape(message) + '</p>';
	}
	var View = Upfront.Views.ObjectView.extend({
		initialize: function () {
			Upfront.Views.ObjectView.prototype.initialize.apply(this, arguments);
			this.requestVersion = 0;
			this.listenTo(this.model, 'community:preview', this.preview);
			this.listenTo(this.model, 'community:preview:clear', this.clearPreview);
		},
		skip_dummy_render: function () { return true; },
		get_content_markup: function () {
			var me = this, kind = this.model.get_property_value_by_name('community_kind'),
				values = {community_kind: kind, community_limit: this.previewLimit !== undefined ?
					this.previewLimit : this.model.get_property_value_by_name('community_limit')},
				key = JSON.stringify(values);
			if (this.previewKey !== key) {
				this.previewKey = key;
				this.previewMarkup = notice(l10n.loading, false);
				var version = ++this.requestVersion;
				function update(markup) {
					if (me.removed || version !== me.requestVersion) return;
					me.previewMarkup = markup;
					me.render();
				}
				function failure(xhr) {
					var response = xhr && xhr.responseJSON, message = response && response.data && response.data.message;
					update(notice(typeof message === 'string' ? message : l10n.error, true));
				}
				function hydrate(markup) {
					var doc = new DOMParser().parseFromString(markup, 'text/html'),
						loader = doc.querySelector('#cpc_activity_ajax_div'),
						items = doc.querySelector('#cpc_activity_array');
					_.each(doc.querySelectorAll('#cpc_activity_items, #cpc_activity_post_div'), function (element) {
						element.style.display = 'block';
					});
					var submit = doc.querySelector('#cpc_activity_post_button');
					if (submit) submit.removeAttribute('disabled');
					if (!loader || !items) {
						update(doc.body.innerHTML);
						return;
					}
					function value(id) {
						var element = doc.getElementById(id);
						return element ? element.textContent : '';
					}
					var user = value('cpc_user_id');
					Upfront.Util.post({
						action: 'cpc_return_activity_posts', user_id: user,
						this_user: value('cpc_this_user'), start: 0, page: value('cpc_page_size'),
						nonce: value('cpc_nonce_' + user),
						data: {arr: items.textContent, atts: value('cpc_atts_array')}
					}, 'html').done(function (html) {
						if (typeof html !== 'string') {
							failure();
							return;
						}
						var content = new DOMParser().parseFromString(html, 'text/html');
						_.each(content.querySelectorAll('script, object, embed'), function (element) {
							element.parentNode.removeChild(element);
						});
						_.each(content.querySelectorAll('*'), function (element) {
							_.each(_.map(element.attributes, function (attribute) { return attribute.name; }), function (name) {
								if (/^on/i.test(name)) element.removeAttribute(name);
							});
						});
						loader.innerHTML = content.body.innerHTML;
						update(doc.body.innerHTML);
					}).fail(failure);
				}
				Upfront.Util.post({action: 'cpc_upfront_preview', nonce: data.nonce, options: key})
					.done(function (response) {
						if (response && response.success && response.data && typeof response.data.html === 'string') {
							hydrate(response.data.html);
						} else {
							failure();
						}
					})
					.fail(failure);
			}
			return '<div class="upfront-community-content upfront-community-' + _.escape(kind) +
				'-content" aria-live="polite">' + this.previewMarkup + '</div>';
		},
		preview: function (value) {
			this.previewLimit = value;
			this.render();
		},
		clearPreview: function () {
			delete this.previewLimit;
			delete this.previewKey;
			this.render();
		},
		remove: function () {
			this.removed = true;
			this.requestVersion++;
			return Upfront.Views.ObjectView.prototype.remove.apply(this, arguments);
		}
	});
	var Panel = RootSettingsPanel.extend({
		initialize: function (options) {
			var model = this.model, kind = model.get_property_value_by_name('community_kind'), config = data.types[kind], fields = [];
			this.options = _.extend({}, options, {title: config.label});
			if (config.has_limit) {
				fields.push(new Upfront.Views.Editor.Field.Select({
					model: this.model, property: 'community_limit', label: l10n.limit,
					values: [{label: l10n.default, value: 'default'}].concat(_.map(['5', '10', '20', '30', '50'], function (value) {
						return {label: value, value: value};
					})),
					change: function (value) { model.trigger('community:preview', value); }
				}));
			}
			this.settings = _([new Upfront.Views.Editor.Settings.Item({model: this.model, title: config.label, fields: fields})]);
		},
		get_title: function () { return data.types[this.model.get_property_value_by_name('community_kind')].label; },
		get_label: function () { return this.get_title(); },
		cleanUp: function () {
			this.model.trigger('community:preview:clear');
			RootSettingsPanel.prototype.cleanUp.apply(this, arguments);
		}
	});
	_.each(data.types, function (config, kind) {
		var ElementView = View.extend({}),
			Model = Upfront.Models.ObjectModel.extend({
			init: function () {
				var properties = _.extend({}, config.defaults);
				properties.element_id = Upfront.Util.get_unique_id(properties.id_slug + '-object');
				this.init_properties(properties);
			}
		});
		var Element = Upfront.Views.Editor.Sidebar.Element.extend({
			priority: 80 + _.indexOf(['members', 'profile', 'activity', 'groups', 'friends'], kind),
			draggable: true,
			render: function () {
				this.$el.addClass('upfront-icon-element upfront-community-element upfront-community-element-' + kind);
				this.$el.text(config.label);
			},
			add_element: function () {
				this.add_module(new Upfront.Models.Module({
					name: '',
					properties: [
						{name: 'element_id', value: Upfront.Util.get_unique_id('module')},
						{name: 'class', value: 'c12 upfront-community-module'},
						{name: 'has_settings', value: 0},
						{name: 'row', value: Upfront.Util.height_to_row(180)}
					],
					objects: [new Model()]
				}));
			}
		});
		var root = '.upfront-community-' + kind + '-content', slug = 'community_' + kind, selectors = {};
		selectors[root] = {label: l10n.container};
		_.each({
			'.cpc-member-card': l10n.cards, '.cpc-group-card': l10n.cards,
			'.cpc-profile-header-block': l10n.cards, '.cpc_activity_item': l10n.cards,
			'.cpc_friends_friend': l10n.cards, 'a': l10n.accent,
			'button': l10n.accent, 'input': l10n.fields, 'textarea': l10n.fields
		}, function (label, selector) { selectors[root + ' ' + selector] = {label: label}; });
		PresetUtil.generatePresetsToPage(slug, styleTpl);
		Upfront.Application.LayoutEditor.add_object('Community' + kind, {
			Model: Model, View: ElementView, PluginElement: Element,
			Settings: ElementSettings.extend({
				title: config.label,
				panels: {
					Settings: Panel,
					Appearance: {
						mainDataCollection: slug + 'Presets', styleElementPrefix: slug + '-preset', ajaxActionSlug: slug,
						panelTitle: l10n.appearance, presetDefaults: Upfront.mainData.presetDefaults[slug], styleTpl: styleTpl,
						stateModules: {Global: [
							{moduleType: 'Colors', options: {title: l10n.colors, single: true, abccolors: [
								{name: 'bgcolor', label: l10n.background}, {name: 'color', label: l10n.text},
								{name: 'card_bg', label: l10n.cards}, {name: 'accent', label: l10n.accent},
								{name: 'button_color', label: l10n.button_text}
							]}},
							{moduleType: 'Typography', options: {state: 'static', title: l10n.typography,
								fields: {typeface: 'fontface', fontstyle: 'fontstyle', weight: 'fontstyle_weight',
									style: 'fontstyle_style', size: 'fontsize', line_height: 'lineheight', color: 'color'}}},
							{moduleType: 'Border', options: {state: 'static', fields: {use: 'useborder', width: 'borderwidth', type: 'bordertype', color: 'bordercolor'}}},
							{moduleType: 'Radius', options: {state: 'static', max_value: 100,
								fields: {use: 'useradius', lock: 'borderradiuslock', radius: 'radius', radius_number: 'radius_number',
									radius1: 'borderradius1', radius2: 'borderradius2', radius3: 'borderradius3', radius4: 'borderradius4'}}}
						]}
					}
				}
			}),
			cssSelectors: selectors, cssSelectorsId: config.defaults.type,
			cssEditorType: {label: config.label, id: config.defaults.id_slug, preset_scope: ' ' + root, preset_container: true}
		});
		Upfront.Models[config.defaults.type] = Model;
		Upfront.Views[config.defaults.view_class] = ElementView;
	});
});
