const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {execFileSync} = require('node:child_process');
const {test} = require('node:test');
const _ = require('underscore');
const {JSDOM} = require('jsdom');
const directory = path.join(__dirname, '../lib/upfront');
const fixture = JSON.parse(execFileSync('php', ['-r', `
	define('ABSPATH', __DIR__); define('CPC_PREFIX', 'cpc');
	function __($value, $domain = '') { return $value; }
	function esc_html__($value, $domain = '') { return htmlspecialchars($value); }
	function esc_html($value) { return htmlspecialchars($value); }
	function esc_attr($value) { return htmlspecialchars($value); }
	function shortcode_exists($shortcode) { return true; }
	function cpc_members_directory() {} function cpc_activity_page() {} function cpc_activity_wall() {}
	function cpc_groups_list() {} function cpc_friends() {}
	function plugins_url($file, $root) { return $file; }
	function wp_create_nonce($action) { return 'preview-nonce'; }
	abstract class Upfront_Plugin_Presets_Server {
		public function get_presets() {
			return array_map(fn($preset) => array_merge(static::get_preset_defaults(), $preset), $this->get_bundled_presets());
		}
	}
	require $argv[1] . '/class-cpc-upfront.php';
	require $argv[1] . '/class-cpc-upfront-presets-server.php';
	$result = array('data' => CPC_Upfront::add_data(array())['community_upfront'], 'l10n' => CPC_Upfront::add_l10n(array())['community_upfront'], 'presets' => array());
	foreach (CPC_Upfront::types() as $kind => $type) {
		$class = 'CPC_Upfront_' . ucfirst($kind) . '_Presets_Server';
		foreach ((new $class())->get_presets() as $properties) {
			ob_start(); include $argv[1] . '/preset-style.html'; $css = ob_get_clean();
			$result['presets'][] = array('properties' => $properties, 'css' => $css);
		}
	}
	echo json_encode($result);
`, directory], {encoding: 'utf8'}));

function load() {
	function Base(options = {}) {
		this.options = options;
		this.model = options.model;
		this.values = {};
		if (this.initialize) this.initialize(options);
	}
	Base.prototype.initialize = function () { if (this.init) this.init(); };
	Base.prototype.init_properties = function (values) { this.values = {...values, ...this.values}; };
	Base.prototype.get_property_value_by_name = function (name) { return this.values[name]; };
	Base.prototype.listenTo = function () {};
	Base.prototype.render = function () { this.markup = this.get_content_markup(); return this; };
	Base.prototype.remove = function () { this.baseRemoved = true; return this; };
	Base.extend = function (definition) {
		const Parent = this;
		function Child(...args) { Parent.apply(this, args); }
		Child.prototype = Object.assign(Object.create(Parent.prototype), definition, {constructor: Child});
		Child.extend = Parent.extend;
		return Child;
	};
	const definitions = {}, generated = [], requests = [];
	const Upfront = {
		data: {community_upfront: fixture.data}, mainData: {presetDefaults: {}},
		Settings: {l10n: {community_upfront: fixture.l10n}},
		Models: {ObjectModel: Base, Module: function (value) { this.data = value; }},
		Views: {ObjectView: Base, Editor: {
			Sidebar: {Element: Base}, Settings: {Item: function (value) { this.fields = value.fields; }},
			Field: {Select: Base}
		}},
		Util: {
			get_unique_id: value => value + '-1', height_to_row: value => value,
			post: payload => {
				const request = {
					payload,
					done(callback) { this.resolve = callback; return this; },
					fail(callback) { this.reject = callback; return this; }
				};
				requests.push(request);
				return request;
			}
		},
		Application: {LayoutEditor: {add_object: (name, value) => { definitions[name] = value; }}}
	};
	vm.runInNewContext(fs.readFileSync(path.join(directory, 'element.js'), 'utf8'), {
		_, Upfront, DOMParser: new JSDOM('').window.DOMParser,
		define: (deps, factory) => factory(Base, Base, {generatePresetsToPage: slug => generated.push(slug)}, '')
	});
	return {definitions, generated, requests, views: Upfront.Views};
}

test('five elements load native live markup independently and preserve native presets', () => {
	const {definitions, generated, requests, views} = load();
	assert.equal(generated.length, 5);
	for (const [kind, config] of Object.entries(fixture.data.types)) {
		const definition = definitions['Community' + kind], element = new definition.PluginElement();
		element.add_module = module => { element.module = module; };
		element.add_element();
		const model = element.module.data.objects[0];
		assert.ok(element.module.data.properties.some(p => p.name === 'class' && /^c12 /.test(p.value)));
		assert.match(model.values.class, /^c24 /);
		assert.equal(views[config.defaults.view_class], definition.View);
		const view = new views[config.defaults.view_class]({model});
		const matches = Object.entries(definitions).filter(([, candidate]) => view instanceof candidate.View);
		assert.deepEqual(matches.map(([name]) => name), ['Community' + kind]);
		assert.match(view.get_content_markup(), /role="status"/);
		const request = requests.at(-1);
		assert.equal(JSON.parse(request.payload.options).community_kind, kind);
		assert.equal(request.payload.nonce, 'preview-nonce');
		request.resolve({success: true, data: {html: '<div inert><article>Native content</article></div>'}});
		assert.match(view.get_content_markup(), /<article>Native content<\/article>/);
		assert.equal(definition.Settings.prototype.panels.Appearance.ajaxActionSlug, 'community_' + kind);
		assert.equal(definition.cssEditorType.preset_scope, ' .upfront-community-' + kind + '-content');
		assert.equal(definition.cssEditorType.preset_container, true);
		assert.equal(config.defaults.type, definition.cssSelectorsId);
	}
});

test('count changes and cancellation reload live data without stale responses replacing current content', () => {
	const {definitions, requests} = load();
	const definition = definitions.Communitymembers, model = new definition.Model();
	const view = new definition.View({model});
	view.get_content_markup();
	view.get_content_markup();
	assert.equal(requests.length, 1);
	view.preview('5');
	assert.equal(JSON.parse(requests[1].payload.options).community_limit, '5');
	requests[1].resolve({success: true, data: {html: '<p>Five real members</p>'}});
	requests[0].resolve({success: true, data: {html: '<p>Stale members</p>'}});
	assert.match(view.get_content_markup(), /Five real members/);
	assert.doesNotMatch(view.get_content_markup(), /Stale members/);
	view.clearPreview();
	assert.equal(JSON.parse(requests[2].payload.options).community_limit, 'default');
	view.remove();
	requests[2].resolve({success: true, data: {html: '<p>Removed view</p>'}});
	assert.equal(view.baseRemoved, true);
	assert.doesNotMatch(view.previewMarkup, /Removed view/);
});

test('live preview failures are visible and do not masquerade as example content', () => {
	const {definitions, requests} = load();
	const definition = definitions.Communitygroups, view = new definition.View({model: new definition.Model()});
	view.get_content_markup();
	requests[0].reject({responseJSON: {data: {message: 'Unavailable <script>bad()</script>'}}});
	assert.match(view.get_content_markup(), /role="alert"/);
	assert.match(view.get_content_markup(), /&lt;script&gt;/);
	assert.doesNotMatch(view.get_content_markup(), /<script>/);
	view.clearPreview();
	requests[1].resolve({success: false});
	assert.match(view.get_content_markup(), /role="alert"/);
});

test('native AJAX activity containers load real posts before displaying the live preview', () => {
	const {definitions, requests} = load();
	const definition = definitions.Communityactivity, view = new definition.View({model: new definition.Model()});
	view.get_content_markup();
	requests[0].resolve({success: true, data: {html: '<div inert><div id="cpc_activity_post_div" style="display:none"><button id="cpc_activity_post_button" disabled>Post</button></div><div id="cpc_activity_items" style="display:none"><div id="cpc_activity_ajax_div"></div></div><div id="cpc_activity_array" style="display:none">[{"ID":42}]</div><div id="cpc_atts_array">[]</div><div id="cpc_user_id">0</div><div id="cpc_this_user">2</div><div id="cpc_page_size">5</div><div id="cpc_nonce_0">native-nonce</div></div>'}});
	assert.equal(requests[1].payload.action, 'cpc_return_activity_posts');
	assert.equal(requests[1].payload.page, '5');
	assert.equal(requests[1].payload.nonce, 'native-nonce');
	assert.equal(requests[1].payload.data.arr, '[{"ID":42}]');
	requests[1].resolve('<div class="cpc_activity_item" onclick="bad()">Actual native post</div><script>bad()</script>');
	assert.match(view.get_content_markup(), /Actual native post/);
	assert.doesNotMatch(view.get_content_markup(), /onclick|<script>|bad\(\)/);
	assert.match(view.get_content_markup(), /style="display:none"/);
	const document = new JSDOM(view.get_content_markup()).window.document;
	assert.equal(document.querySelector('#cpc_activity_items').style.display, 'block');
	assert.equal(document.querySelector('#cpc_activity_post_div').style.display, 'block');
	assert.equal(document.querySelector('#cpc_activity_post_button').disabled, false);
	assert.ok(document.querySelector('[inert]'));
});

test('editor and frontend presets produce matching scoped colors for every community type', () => {
	const template = _.template(fs.readFileSync(path.join(directory, 'preset-style.html'), 'utf8'), {
		interpolate: /<\?php echo (.+?) \?>/g, evaluate: /<\?php (.+?) \?>/g
	});
	for (const {properties, css} of fixture.presets) {
		for (const style of [css, template({$properties: properties, empty: value => !value})]) {
			const kind = properties.community_kind;
			const html = `<div id="page"><div class="${properties.id}"><div class="upfront-community-${kind}-content"><div class="cpc-member-card"><p>Text</p><a>Link</a><button>Button</button></div></div><div class="other"><p>Other</p></div></div></div>`;
			const dom = new JSDOM(`<style>#page p {color:rgb(128, 0, 128)} ${style}</style>${html}`);
			try {
				const document = dom.window.document;
				for (const [selector, attribute, property] of [
					[`.upfront-community-${kind}-content`, 'backgroundColor', 'bgcolor'],
					['.cpc-member-card', 'backgroundColor', 'card_bg'],
					['.cpc-member-card p', 'color', 'color'],
					['.cpc-member-card a', 'color', 'accent'],
					['.cpc-member-card button', 'color', 'button_color']
				]) {
					const expected = document.createElement('span');
					expected.style.color = properties[property];
					assert.equal(dom.window.getComputedStyle(document.querySelector(selector))[attribute], expected.style.color, `${kind}/${properties.id}: ${property}`);
				}
				assert.equal(dom.window.getComputedStyle(document.querySelector('.other p')).color, 'rgb(128, 0, 128)');
			} finally { dom.window.close(); }
		}
	}
});
