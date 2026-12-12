/* Block "Personen": Personen einer Gruppe als Karten */
(function (blocks, el, be, comp, SSR) {
	var h = el.createElement;
	var cfg = window.sgnlPeople || { groups: [], admin: '' };
	blocks.registerBlockType('sgnl/people', {
		edit: function (props) {
			var a = props.attributes;
			return h('div', be.useBlockProps(),
				h(be.InspectorControls, null,
					h(comp.PanelBody, { title: 'Personen', initialOpen: true },
						h(comp.SelectControl, {
							label: 'Gruppe', value: a.group, __nextHasNoMarginBottom: true,
							help: 'Z. B. Vorstand, Trainerteam oder eine Mannschaft.',
							options: [{ label: '– Gruppe wählen –', value: '' }].concat(cfg.groups),
							onChange: function (v) { props.setAttributes({ group: v }); }
						}),
						cfg.admin ? h('p', { style: { marginTop: '16px' } }, h('a', { href: cfg.admin, target: '_blank' }, 'Personen bearbeiten ↗')) : null
					)
				),
				a.group
					? h(SSR, { block: 'sgnl/people', attributes: { group: a.group, align: a.align } })
					: h(comp.Placeholder, { icon: 'groups', label: 'Personen', instructions: 'Gruppe auswählen – die Personen werden unter „Personen“ gepflegt.' },
						h(comp.SelectControl, {
							value: a.group, __nextHasNoMarginBottom: true,
							options: [{ label: '– Gruppe wählen –', value: '' }].concat(cfg.groups),
							onChange: function (v) { props.setAttributes({ group: v }); }
						}))
			);
		},
		save: function () { return null; }
	});
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender);
