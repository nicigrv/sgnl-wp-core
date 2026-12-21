/* SG Neptun – Formular „Kontaktdaten ändern“: nur gewählte Bereiche zeigen */
(function () {
	document.querySelectorAll('.sgnl-kd').forEach(function (root) {
		var form = root.querySelector('form');
		if (!form) { return; }
		root.classList.add('is-js');

		function sync() {
			root.querySelectorAll('[data-sgnl-kd-for]').forEach(function (sec) {
				var key = sec.getAttribute('data-sgnl-kd-for');
				var on = key === 'eltern'
					? !!root.querySelector('[data-sgnl-kd-eltern]:checked')
					: !!root.querySelector('[data-sgnl-kd-bereich="' + key + '"]:checked');
				sec.hidden = !on;
				// Pflichtfelder nur in sichtbaren Bereichen prüfen
				sec.querySelectorAll('[data-req]').forEach(function (f) { f.required = on; });
			});
		}
		form.addEventListener('change', sync);
		sync();

		form.addEventListener('submit', function (e) {
			// Mindestens ein Bereich
			var chips = root.querySelector('.sgnl-kd__chips');
			if (chips && !root.querySelector('[data-sgnl-kd-bereich]:checked')) {
				e.preventDefault();
				chips.classList.add('has-error');
				chips.scrollIntoView({ behavior: 'smooth', block: 'center' });
				return;
			}
			if (!form.checkValidity()) {
				e.preventDefault();
				form.reportValidity();
				return;
			}
			var btn = form.querySelector('button[type="submit"]');
			if (btn) { btn.disabled = true; btn.textContent = 'Wird gesendet …'; }
		});
		form.addEventListener('change', function (e) {
			if (e.target.matches('[data-sgnl-kd-bereich]')) { root.querySelector('.sgnl-kd__chips').classList.remove('has-error'); }
		});

		// Nach dem Absenden mit Fehlern: Hinweis vorlesen und hinscrollen
		var alert = root.querySelector('.sgnl-kd__alert');
		if (alert) { alert.focus(); }
	});
	// Code eingeben: Knöpfe gegen Doppelklick sperren
	document.querySelectorAll('.sgnl-kd__codeform, .sgnl-kd__resend').forEach(function (f) {
		f.addEventListener('submit', function () { f.querySelector('button').disabled = true; });
	});
	var done = document.querySelector('.sgnl-kd__done');
	if (done && !done.querySelector('#sgnl-kd-code')) { done.focus(); }
})();
