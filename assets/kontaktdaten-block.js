/* Block „Kontaktdaten ändern“ – Vorschau im Editor, Meldungen unter Dashboard → Datenänderungen */
(function (blocks, el, be, comp, SSR) {
	var h = el.createElement;
	var cfg = window.sgnlKd || {};
	blocks.registerBlockType('sgnl/kontaktdaten', {
		edit: function (props) {
			return h('div', be.useBlockProps(),
				h(be.InspectorControls, null,
					h(comp.PanelBody, { title: 'Kontaktdaten ändern', initialOpen: true },
						h('p', null, 'Mitglieder melden hier neue Anschrift, Telefon oder E-Mail (Bankverbindung nur per E-Mail). Jede Meldung wird unter Dashboard → Datenänderungen gespeichert (mit PDF) und per Mail gemeldet.'),
						h('p', null, h(comp.Button, { variant: 'secondary', href: cfg.list, target: '_blank' }, 'Meldungen ansehen')),
						h('p', null, h(comp.Button, { variant: 'tertiary', href: cfg.settings, target: '_blank' }, 'Empfänger, Text über dem Formular'))
					)
				),
				h(comp.Disabled, null, h(SSR, { block: 'sgnl/kontaktdaten', attributes: props.attributes }))
			);
		},
		save: function () { return null; }
	});
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender);
