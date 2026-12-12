/* Block „Instagram“ */
(function (blocks, el, be, comp, SSR) {
	var h = el.createElement;
	blocks.registerBlockType('sgnl/instagram', {
		edit: function (props) {
			var a = props.attributes;
			return h('div', be.useBlockProps(),
				h(be.InspectorControls, null,
					h(comp.PanelBody, { title: 'Instagram', initialOpen: true },
						h(comp.SelectControl, {
							label: 'Anzahl Beiträge', value: String(a.anzahl || 6), __nextHasNoMarginBottom: true,
							options: [3, 4, 6, 8, 9, 12].map(function (n) { return { label: String(n), value: String(n) }; }),
							onChange: function (v) { props.setAttributes({ anzahl: parseInt(v, 10) || 6 }); }
						}),
						h('div', { style: { height: '16px' } }),
						h(comp.ToggleControl, {
							label: 'Kopfzeile mit Konto und „Folgen“', checked: a.kopf !== false, __nextHasNoMarginBottom: true,
							onChange: function (v) { props.setAttributes({ kopf: v }); }
						}),
						a.kopf !== false ? h(comp.TextControl, {
							label: 'Text unter dem Kontonamen', value: a.text || '', placeholder: 'Neues aus dem Vereinsleben', __nextHasNoMarginBottom: true,
							onChange: function (v) { props.setAttributes({ text: v }); }
						}) : null,
						h('p', { style: { marginTop: '16px' } }, h('a', { href: (window.sgnlInsta || {}).settingsUrl, target: '_blank', rel: 'noopener' }, 'Instagram-Verbindung einrichten ↗'))
					)
				),
				h(SSR, { block: 'sgnl/instagram', attributes: a })
			);
		},
		save: function () { return null; }
	});
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender);
