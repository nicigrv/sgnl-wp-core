// Browser-Tests: Block-Editor (alle Blöcke gültig), Website ohne JS-Fehler,
// Bedienung (Ansicht, Filter, Reiter) und Screenshots (Desktop + Handy) als Artefakt.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const CI = path.join(__dirname, '..', 'ci');
const SHOTS = path.join(__dirname, 'shots');
fs.mkdirSync(SHOTS, { recursive: true });

let failed = 0;
const ok = (m) => console.log('  ok   ' + m);
const fail = (m) => { console.log('  FAIL ' + m); failed++; };

(async () => {
  const browser = await chromium.launch();
  const urls = fs.readFileSync(path.join(CI, 'urls.txt'), 'utf8').split('\n').filter(u => u && !u.includes('wp-json') && !u.includes('pdf'));
  const ids = fs.readFileSync(path.join(CI, 'editor-ids.txt'), 'utf8').trim().split(/\s+/);

  // --- Website ---
  console.log('== Website');
  for (const [name, viewport] of [['desktop', { width: 1400, height: 900 }], ['handy', { width: 390, height: 844 }]]) {
    const ctx = await browser.newContext({ viewport });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push(m.text()); });
    for (const u of urls) {
      errors.length = 0;
      await page.goto(BASE + u, { waitUntil: 'networkidle' });
      // Cookie-Banner: „Nur notwendige“ (damit er die Screenshots nicht verdeckt)
      const nec = page.locator('#sgnl-consent button', { hasText: 'Nur notwendige' });
      if (await nec.count() && await nec.first().isVisible()) { await nec.first().click(); await page.waitForTimeout(200); }
      const file = (u.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'start') + '-' + name + '.png';
      await page.screenshot({ path: path.join(SHOTS, file), fullPage: true });
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      if (errors.length) fail(`${u} (${name}): JS-Fehler: ${errors.join(' | ')}`); else ok(`${u} (${name}) ohne JS-Fehler`);
      if (overflow > 2) fail(`${u} (${name}): Seite ist ${overflow}px zu breit`);
    }
    await ctx.close();
  }

  // --- Instagram: Bilder vom eigenen Server, keine Verbindung zu Instagram ---
  console.log('== Instagram');
  {
    const ig = urls.find(u => /instagram-test/.test(u));
    const ctx = await browser.newContext({ viewport: { width: 1400, height: 900 } });
    const page = await ctx.newPage();
    const fremd = [];
    page.on('request', r => { if (/instagram\.com|cdninstagram|fbcdn|facebook/.test(new URL(r.url()).hostname)) fremd.push(r.url()); });
    await page.goto(BASE + ig, { waitUntil: 'networkidle' });
    const n = await page.$$eval('.sgnl-insta__post img', imgs => imgs.filter(i => i.complete && i.naturalWidth > 0).length);
    n === 2 ? ok('Instagram: 2 Bilder geladen') : fail('Instagram: ' + n + ' Bilder');
    fremd.length ? fail('Instagram: Verbindung zu ' + fremd[0]) : ok('Instagram: Besucher laden nichts von Instagram');
    const href = await page.getAttribute('.sgnl-insta__post', 'target');
    href === '_blank' ? ok('Instagram: Beitrag öffnet in neuem Fenster') : fail('Instagram: target ' + href);
    await page.hover('.sgnl-insta__post');
    await page.waitForTimeout(400);
    await page.screenshot({ path: path.join(SHOTS, 'instagram-hover.png'), fullPage: false });
    await ctx.close();
  }

  // --- Kontaktdaten ändern: Bereiche aufklappen, Hinweis Bankverbindung, Absenden ---
  console.log('== Kontaktdaten ändern');
  {
    const kd = urls.find(u => /kontaktdaten/.test(u));
    for (const [name, viewport] of [['desktop', { width: 1400, height: 900 }], ['handy', { width: 390, height: 844 }]]) {
      const page = await browser.newPage({ viewport });
      await page.goto(BASE + kd, { waitUntil: 'networkidle' });
      const nec = page.locator('#sgnl-consent button', { hasText: 'Nur notwendige' });
      if (await nec.count() && await nec.first().isVisible()) { await nec.first().click(); await page.waitForTimeout(200); }
      const shown = () => page.$$eval('.sgnl-kd__section[data-sgnl-kd-for]', els => els.filter(e => e.offsetParent !== null).map(e => e.dataset.sgnlKdFor).join(','));
      const s0 = await shown();
      s0 === '' ? ok(`Kontaktdaten (${name}): anfangs nur die Grundangaben`) : fail(`Kontaktdaten (${name}): sichtbar ${s0}`);
      // Ohne Bereich absenden → Hinweis, kein Absenden
      await page.click('.sgnl-kd__submit button');
      (await page.$('.sgnl-kd__chips.has-error')) ? ok(`Kontaktdaten (${name}): ohne Bereich nicht abschickbar`) : fail(`Kontaktdaten (${name}): ohne Bereich abgeschickt`);
      await page.click('.sgnl-kd__chip:has-text("Anschrift")');
      await page.click('.sgnl-kd__chip:has-text("Telefon")');
      await page.check('input[data-sgnl-kd-eltern]');
      const s1 = await shown();
      s1 === 'eltern,anschrift,telefon' ? ok(`Kontaktdaten (${name}): gewählte Bereiche klappen auf`) : fail(`Kontaktdaten (${name}): sichtbar ${s1}`);
      await page.fill('#sgnl-kd-vorname', 'Browser');
      await page.fill('#sgnl-kd-nachname', 'Test ' + name);
      await page.fill('#sgnl-kd-geburtsdatum', '2014-06-07');
      await page.fill('#sgnl-kd-melder-name', 'Mama Test');
      await page.fill('#sgnl-kd-strasse', 'Am Biedensand 1');
      await page.fill('#sgnl-kd-plz', '68623');
      await page.fill('#sgnl-kd-ort', 'Lampertheim');
      await page.fill('#sgnl-kd-mobil', '0170 1234567');
      (await page.$('#sgnl-kd-iban')) ? fail(`Kontaktdaten (${name}): IBAN-Feld vorhanden`) : ok(`Kontaktdaten (${name}): kein IBAN-Feld`);
      (await page.isVisible('.sgnl-kd__bank a[href^="mailto:"]')) ? ok(`Kontaktdaten (${name}): Hinweis „Bankverbindung per E-Mail“`) : fail(`Kontaktdaten (${name}): Hinweis Bankverbindung fehlt`);
      await page.fill('#sgnl-kd-kontakt-email', 'mama@example.org');
      await page.check('#sgnl-kd-datenschutz');
      await page.screenshot({ path: path.join(SHOTS, `kontaktdaten-ausgefuellt-${name}.png`), fullPage: true });
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      overflow > 2 ? fail(`Kontaktdaten (${name}): Seite ${overflow}px zu breit`) : ok(`Kontaktdaten (${name}): passt in die Breite`);
      await page.waitForTimeout(3200);
      await Promise.all([page.waitForNavigation(), page.click('.sgnl-kd__submit button')]);
      (await page.isVisible('#sgnl-kd-code')) ? ok(`Kontaktdaten (${name}): Seite „Code eingeben“`) : fail(`Kontaktdaten (${name}): Code-Seite fehlt (${(await page.textContent('.sgnl-kd__alert').catch(() => '')) || ''})`);
      await page.screenshot({ path: path.join(SHOTS, `kontaktdaten-code-${name}.png`), fullPage: false });
      await page.fill('#sgnl-kd-code', '111111');
      await Promise.all([page.waitForNavigation(), page.click('.sgnl-kd__codeform button')]);
      (await page.isVisible('#sgnl-kd-code-err')) ? ok(`Kontaktdaten (${name}): falscher Code abgelehnt`) : fail(`Kontaktdaten (${name}): falscher Code nicht abgelehnt`);
      await page.screenshot({ path: path.join(SHOTS, `kontaktdaten-code-falsch-${name}.png`), fullPage: false });
      await page.fill('#sgnl-kd-code', '123456');
      await Promise.all([page.waitForNavigation(), page.click('.sgnl-kd__codeform button')]);
      (await page.isVisible('.sgnl-kd__done:not(.sgnl-kd__code)')) ? ok(`Kontaktdaten (${name}): bestätigt, Danke-Meldung`) : fail(`Kontaktdaten (${name}): keine Danke-Meldung (${(await page.textContent('.sgnl-kd__alert').catch(() => '')) || ''})`);
      await page.screenshot({ path: path.join(SHOTS, `kontaktdaten-danke-${name}.png`), fullPage: false });
      await page.close();
    }
  }

  // --- Team-Karten: mittig bzw. bündig mit der Überschrift ---
  console.log('== Mannschaften');
  {
    const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
    await page.goto(BASE + '/ueber-uns/unsere-mannschaften/', { waitUntil: 'networkidle' });
    const tiles = await page.$$eval('.sgnl-albums.is-teams .sgnl-album', els => els.map(e => e.textContent.trim()));
    tiles.length === 2 ? ok('Übersicht zeigt 2 Mannschafts-Kacheln') : fail('Mannschafts-Kacheln: ' + tiles.length);
    await page.goto(BASE + '/ueber-uns/unsere-mannschaften/1-mannschaft/', { waitUntil: 'networkidle' });
    const m = await page.evaluate(() => {
      const grids = [...document.querySelectorAll('.sgnl-team')];
      const res = grids.map(g => {
        const head = g.previousElementSibling;
        const cards = [...g.children].map(c => c.getBoundingClientRect());
        const gr = g.getBoundingClientRect();
        const left = Math.min(...cards.map(c => c.left)), right = Math.max(...cards.map(c => c.right));
        return { left: g.classList.contains('is-team-left'), headLeft: head.getBoundingClientRect().left, cardLeft: left,
          gap: Math.abs((left - gr.left) - (gr.right - right)), sameRow: cards.every(c => Math.abs(c.top - cards[0].top) < 2) };
      });
      return res;
    });
    const c = m.find(x => !x.left), l = m.find(x => x.left);
    c && c.gap < 3 && c.sameRow ? ok('Team-Karten mittig') : fail('Team-Karten nicht mittig: ' + JSON.stringify(c));
    l && Math.abs(l.cardLeft - l.headLeft) < 3 ? ok('Team-Karten linksbündig auf einer Linie mit der Überschrift') : fail('Linksbündig verschoben: ' + JSON.stringify(l));
    await page.screenshot({ path: path.join(SHOTS, 'mannschaft-team-karten.png'), fullPage: true });
    await page.close();
  }

  // --- Trainingszeiten: Filter und Ansicht ---
  console.log('== Trainingszeiten');
  {
    const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
    await page.goto(BASE + '/ueber-uns/trainingszeiten/', { waitUntil: 'networkidle' });
    const vis = sel => page.$$eval(sel, els => els.filter(e => e.offsetParent !== null).length);
    const allDays = await vis('.sgnl-tday');
    allDays === 6 ? ok('Wochenplan: 6 Trainingstage') : fail('Wochenplan zeigt ' + allDays + ' Tage');
    await page.click('.sgnl-training__chip:has-text("1. Mannschaft")');
    const s1 = await vis('.sgnl-tr'), d1 = await vis('.sgnl-tday');
    s1 === 3 && d1 === 3 ? ok('Filter „1. Mannschaft“: 3 Einheiten an 3 Tagen') : fail(`Filter: ${s1} Einheiten, ${d1} Tage`);
    await page.screenshot({ path: path.join(SHOTS, 'training-filter.png'), fullPage: true });
    await page.click('.sgnl-training__views button[data-view="groups"]');
    const g1 = await vis('.sgnl-tgroup');
    g1 === 1 ? ok('Ansicht „Nach Gruppen“ mit Filter: 1 Gruppe') : fail('Nach Gruppen: ' + g1);
    await page.click('.sgnl-training__chip[data-group=""]');
    const gAll = await vis('.sgnl-tgroup');
    gAll >= 9 ? ok('Alle Gruppen: ' + gAll + ' Karten') : fail('Alle Gruppen: ' + gAll);
    await page.screenshot({ path: path.join(SHOTS, 'training-gruppen.png'), fullPage: true });
    await page.reload({ waitUntil: 'networkidle' });
    const kept = await page.getAttribute('.sgnl-training', 'data-view');
    kept === 'groups' ? ok('Gewählte Ansicht wird gemerkt') : fail('Ansicht nicht gemerkt: ' + kept);
    await page.close();
  }

  // --- Bedienung ---
  console.log('== Bedienung');
  {
    const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
    await page.goto(BASE + '/terminplan/', { waitUntil: 'networkidle' });
    await page.click('.sgnl-events__switch button[data-view="tiles"]');
    (await page.getAttribute('.sgnl-events', 'data-view')) === 'tiles' ? ok('Umschalten auf Kacheln') : fail('Kacheln lassen sich nicht einschalten');
    await page.click('.sgnl-events__filter button[data-cat="ferien"]');
    const visible = await page.$$eval('.sgnl-event:not([hidden])', els => els.map(e => e.dataset.cat));
    visible.length && visible.every(c => c.split(' ').includes('ferien')) ? ok('Filter „Ferien“ zeigt nur Ferien') : fail('Filter funktioniert nicht: ' + visible.join(','));

    await page.goto(BASE + '/datenbank/#termine', { waitUntil: 'networkidle' });
    (await page.getAttribute('.sgnl-db__tab[data-tab="termine"]', 'aria-selected')) === 'true' ? ok('Datenbank: Reiter aus der Adresse (#termine)') : fail('Datenbank: #termine nicht ausgewählt');
    const external = [];
    page.on('request', r => { if (/webclub/i.test(r.url())) external.push(r.url()); });
    await page.click('.sgnl-db__tab[data-tab="ergebnisse"]');
    (await page.evaluate(() => location.hash)) === '#ergebnisse' ? ok('Datenbank: Reiterwechsel ändert die Adresse') : fail('Datenbank: Adresse nicht geändert');
    (await page.$('.sgnl-db [data-act="open"]')) ? fail('Datenbank: Link „Neues Fenster“ ist noch da') : ok('Datenbank: kein Link „Neues Fenster“');
    const loaded = await page.waitForFunction(() => {
      const b = document.querySelector('.sgnl-db__panel[data-tab="ergebnisse"] .sgnl-db__body');
      const f = b && b.querySelector('iframe');
      const d = f && f.contentDocument;
      return !!(b && b.hasAttribute('data-auto') && d && d.querySelector('table tbody tr'));
    }, null, { timeout: 45000 }).then(() => true).catch(() => false);
    const measureFit = () => page.evaluate(() => {
      const f = document.querySelector('.sgnl-db__panel[data-tab="ergebnisse"] .sgnl-db__body iframe');
      return { frame: f.getBoundingClientRect().height, content: f.contentDocument.body.scrollHeight };
    });
    let fitted = null;
    if (loaded) {
      // Inhalt wird nachgeladen → der Rahmen wächst mit (kurz warten, bis er nachgezogen hat)
      await page.waitForFunction(() => {
        const f = document.querySelector('.sgnl-db__panel[data-tab="ergebnisse"] .sgnl-db__body iframe');
        return f.getBoundingClientRect().height >= f.contentDocument.body.scrollHeight - 4;
      }, null, { timeout: 10000 }).catch(() => {});
      fitted = await measureFit();
    }
    if (fitted === null) {
      console.log('  WARN Ergebnisse nicht geladen (webclub nicht erreichbar?) – Höhenprüfung übersprungen');
    } else {
      fitted.frame >= fitted.content - 4 ? ok(`Datenbank: Rahmen passt sich an (${Math.round(fitted.frame)}px, kein Scrollen im Rahmen)`) : fail(`Datenbank: Rahmen ${fitted.frame}px < Inhalt ${fitted.content}px`);
      await page.screenshot({ path: path.join(SHOTS, 'datenbank-ergebnisse-desktop.png'), fullPage: true });
    }
    external.length ? fail('Browser lädt etwas von webclub: ' + external[0]) : ok('Browser lädt nichts von webclub');
    await page.click('.sgnl-db__tab[data-tab="live"]');
    (await page.isVisible('.sgnl-live')) ? ok('Datenbank: Live-Reiter') : fail('Datenbank: Live nicht sichtbar');
    await page.screenshot({ path: path.join(SHOTS, 'datenbank-live-desktop.png'), fullPage: true });
    await page.close();
  }

  // --- Block-Editor ---
  console.log('== Block-Editor');
  {
    const page = await browser.newPage({ viewport: { width: 1400, height: 900 } });
    await page.goto(BASE + '/wp-login.php');
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'admin');
    await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
    for (const id of ids) {
      await page.goto(`${BASE}/wp-admin/post.php?post=${id}&action=edit`, { waitUntil: 'domcontentloaded' });
      await page.waitForFunction(() => window.wp && wp.data && wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId(), null, { timeout: 60000 });
      await page.waitForTimeout(1500);
      const res = await page.evaluate(() => {
        const bad = []; let total = 0;
        const walk = bs => bs.forEach(b => { total++; if (!b.isValid) bad.push(b.name); walk(b.innerBlocks || []); });
        walk(wp.data.select('core/block-editor').getBlocks());
        return { total, bad, title: wp.data.select('core/editor').getEditedPostAttribute('title') };
      });
      res.bad.length ? fail(`Editor „${res.title}“: ungültige Blöcke ${res.bad.join(', ')}`) : ok(`Editor „${res.title}“: ${res.total} Blöcke gültig`);
    }
    // Instagram-Einstellungen
    {
      await page.goto(`${BASE}/wp-admin/options-general.php?page=sgnl-instagram`, { waitUntil: 'networkidle' });
      const t = await page.content();
      /@sgneptun_test/.test(t) && /Jetzt aktualisieren/.test(t) && !/IGAA/.test(t) ? ok('Einstellungen → Instagram: verbunden, Schlüssel verborgen') : fail('Einstellungen → Instagram');
      await page.screenshot({ path: path.join(SHOTS, 'admin-instagram.png'), fullPage: true });
    }
    // Trainingszeiten bearbeiten
    {
      await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_event&page=sgnl-training`, { waitUntil: 'networkidle' });
      const rows = await page.$$eval('#sgnl-ta-rows tr', r => r.length);
      rows === 19 ? ok('Trainingszeiten-Tabelle: 19 Zeilen') : fail('Trainingszeiten-Tabelle: ' + rows);
      await page.click('#sgnl-ta-add');
      const last = page.locator('#sgnl-ta-rows tr').last();
      await last.locator('select[name$="[day]"]').selectOption('7');
      await last.locator('.sgnl-ta__hm').first().fill('10:00');
      await last.locator('.sgnl-ta__hm').nth(1).fill('11');
      const gruppen = await last.locator('select.sgnl-ta__group option').allTextContents();
      gruppen.includes('1. Mannschaft') ? ok('Trainingszeiten: Gruppe aus der Liste wählbar') : fail('Gruppenliste: ' + gruppen.join(', '));
      await last.locator('select.sgnl-ta__group').selectOption({ label: '1. Mannschaft' });
      await last.locator('.sgnl-ta__tr summary').click();
      const haken = last.locator('.sgnl-ta__trlist input[type="checkbox"]').first();
      const trainer = ((await last.locator('.sgnl-ta__trlist label').first().textContent()) || '').trim();
      await haken.check();
      (await last.locator('.sgnl-ta__tr summary').textContent()).includes(trainer) ? ok('Übungsleiter per Haken: ' + trainer) : fail('Zusammenfassung zeigt den Übungsleiter nicht');
      await page.screenshot({ path: path.join(SHOTS, 'admin-trainingszeiten.png'), fullPage: true });
      await Promise.all([page.waitForNavigation(), page.click('#sgnl-ta-form button[type="submit"]')]);
      const saved = await page.$$eval('#sgnl-ta-rows tr', r => r.length);
      saved === 20 ? ok('Neue Trainingszeit gespeichert') : fail('Nach dem Speichern: ' + saved + ' Zeilen');
      await page.goto(BASE + '/ueber-uns/trainingszeiten/', { waitUntil: 'networkidle' });
      const html = await page.content();
      html.includes('Sonntag') && html.includes(trainer) ? ok('… und auf der Website sichtbar') : fail('Neue Zeit fehlt auf der Website');
      await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_person`, { waitUntil: 'networkidle' });
      const personen = await page.$$eval('#the-list tr', r => r.length);
      personen >= 10 ? ok('Personen-Liste: ' + personen + ' Personen') : fail('Personen-Liste: ' + personen);
      await page.screenshot({ path: path.join(SHOTS, 'admin-personen.png'), fullPage: true });
      await Promise.all([page.waitForNavigation(), page.click('a.row-title:has-text("Christel Mörstedt")')]);
      const rz = await page.$$eval('input[name^="sgnl_p[rollen]"]', r => r.length);
      rz > 0 ? ok('Person bearbeiten: Aufgabe je Gruppe (' + rz + ' Felder)') : fail('Aufgabe je Gruppe fehlt');
      await page.screenshot({ path: path.join(SHOTS, 'admin-person.png'), fullPage: true });
      await page.goto(`${BASE}/wp-admin/edit-tags.php?taxonomy=sgnl_gruppe&post_type=sgnl_person`, { waitUntil: 'networkidle' });
      const gh = await page.content();
      /Vorstand/.test(gh) && /automatisch alle Trainer \(([1-9]\d*)\)/.test(gh) ? ok('Gruppen: Vorstand und Trainerteam mit ' + gh.match(/automatisch alle Trainer \((\d+)\)/)[1] + ' Personen') : fail('Gruppen fehlen');
      await page.screenshot({ path: path.join(SHOTS, 'admin-gruppen.png'), fullPage: true });
    }
    // Mannschaften-Übersicht: Bildauswahl im Editor
    {
      const tid = ids[ids.length - 1];
      await page.goto(`${BASE}/wp-admin/post.php?post=${tid}&action=edit`, { waitUntil: 'domcontentloaded' });
      await page.waitForFunction(() => window.wp && wp.data && wp.data.select('core/block-editor').getBlocks().length, null, { timeout: 60000 });
      const cid = await page.evaluate(() => { const b = wp.data.select('core/block-editor').getBlocks().find(x => x.name === 'sgnl/albums'); if (b) { wp.data.dispatch('core/block-editor').selectBlock(b.clientId); } return b ? b.clientId : null; });
      if (!cid) { fail('Editor: Mannschaften-Übersicht nicht gefunden'); }
      else {
        const ed = page.frameLocator('iframe[name="editor-canvas"]');
        const sidebar = page.locator('.interface-complementary-area, .editor-sidebar').first();
        const okPanel = await page.waitForFunction(() => /Bilder der Mannschaften/.test(document.body.innerText) && /1\. Mannschaft/.test(document.body.innerText), null, { timeout: 30000 }).then(() => true).catch(() => false);
        okPanel ? ok('Editor: Bildauswahl je Mannschaft sichtbar') : fail('Editor: Bildauswahl fehlt');
        await page.screenshot({ path: path.join(SHOTS, 'admin-mannschaften-bilder.png'), fullPage: false });
      }
    }
    // Datenänderungen
    {
      await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_kontakt`, { waitUntil: 'networkidle' });
      const rows = await page.$$eval('#the-list tr', r => r.map(x => x.textContent));
      rows.some(t => /Test desktop, Browser/.test(t) && /neu/.test(t)) ? ok('Datenänderungen: Meldung aus dem Browser-Test in der Liste (neu)') : fail('Datenänderungen: Liste ' + rows.length);
      const bubble = await page.textContent('#menu-posts-sgnl_kontakt .awaiting-mod').catch(() => '');
      Number(bubble) >= 2 ? ok('Datenänderungen: Zähler im Menü (' + bubble + ')') : fail('Datenänderungen: Zähler „' + bubble + '“');
      await page.screenshot({ path: path.join(SHOTS, 'admin-datenaenderungen.png'), fullPage: true });
      const href = await page.getAttribute('#the-list tr:has-text("Test desktop") .column-sgnl_kd_pdf a', 'href');
      const res = await page.request.get(href);
      res.headers()['content-type'] === 'application/pdf' && (await res.body()).slice(0, 4).toString() === '%PDF' ? ok('Datenänderungen: PDF herunterladbar') : fail('Datenänderungen: PDF ' + res.status());
      await Promise.all([page.waitForNavigation(), page.click('a.row-title:has-text("Test desktop")')]);
      const txt = await page.textContent('#sgnl-kd-angaben');
      /0170 1234567/.test(txt) && /Am Biedensand 1/.test(txt) && /Mama Test/.test(txt) ? ok('Meldung ansehen: alle Angaben') : fail('Meldung ansehen: Angaben fehlen');
      await page.check('input[name="sgnl_kd_erledigt"]');
      await page.fill('#sgnl-kd-notiz', 'In Mitgliederverwaltung eingetragen');
      await Promise.all([page.waitForNavigation(), page.click('#publish')]);
      (await page.isChecked('input[name="sgnl_kd_erledigt"]')) && (await page.inputValue('#sgnl-kd-notiz')) === 'In Mitgliederverwaltung eingetragen' ? ok('Meldung: als erledigt gespeichert, Notiz bleibt') : fail('Meldung: Status/Notiz nicht gespeichert');
      await page.screenshot({ path: path.join(SHOTS, 'admin-datenaenderung.png'), fullPage: true });
      await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_kontakt&page=sgnl-kontaktdaten`, { waitUntil: 'networkidle' });
      (await page.locator('text=Das Formular steht auf der Seite').count()) ? ok('Datenänderungen → Einstellungen: Seite gefunden') : fail('Einstellungen: Seite nicht gefunden');
      await page.screenshot({ path: path.join(SHOTS, 'admin-datenaenderungen-einstellungen.png'), fullPage: true });
    }
    // E-Mail-Versand
    {
      await page.goto(`${BASE}/wp-admin/options-general.php?page=sgnl-mail`, { waitUntil: 'networkidle' });
      /Nicht eingerichtet/.test(await page.textContent('#sgnl-mail-status')) ? ok('E-Mail-Versand: Einstellungsseite') : fail('E-Mail-Versand: Status fehlt');
      (await page.isDisabled('button[value="test"]')) ? ok('E-Mail-Versand: Test erst nach dem Einrichten') : fail('E-Mail-Versand: Test ohne Zugangsdaten möglich');
      await page.screenshot({ path: path.join(SHOTS, 'admin-mail.png'), fullPage: true });
    }
    // Mediathek-Ordner (Raster, Drag & Drop, Menü, Medienauswahl, Liste)
    {
      const mf = JSON.parse(fs.readFileSync(path.join(CI, 'mf.json'), 'utf8'));
      const jsErr = [];
      const onErr = e => jsErr.push(e.message);
      const onCon = m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) jsErr.push(m.text()); };
      page.on('pageerror', onErr);
      page.on('console', onCon);
      await page.goto(`${BASE}/wp-admin/upload.php?mode=grid`, { waitUntil: 'networkidle' });
      await page.evaluate(() => { localStorage.removeItem('sgnlMF.grid'); localStorage.removeItem('sgnlMF.modal'); });
      await page.goto(`${BASE}/wp-admin/upload.php?mode=grid`, { waitUntil: 'networkidle' });
      const side = page.locator('.sgnl-mf-side');
      const row = id => side.locator(`.sgnl-mf__row[data-folder="${id}"]`);
      const names = (sel) => page.$$eval(sel + ' li.attachment', li => li.map(x => x.getAttribute('aria-label')).sort().join(','));
      const waitNames = (sel, want) => page.waitForFunction(([s, w]) => [...document.querySelectorAll(s + ' li.attachment')].map(x => x.getAttribute('aria-label')).sort().join(',') === w, [sel, want], { timeout: 15000 }).then(() => true).catch(() => false);
      const grid = '.attachments-browser .attachments';
      (await side.isVisible()) && (await side.locator('.sgnl-mf__row', { hasText: 'Verwaist' }).count()) === 1
        ? ok('Mediathek: Ordnerbaum links mit den übernommenen FileBird-Ordnern') : fail('Mediathek: Ordnerbaum fehlt');
      await row(mf.training).click();
      (await waitNames(grid, 'Training-1')) ? ok('Mediathek: Ordner anklicken zeigt seine Dateien') : fail('Mediathek: Ordner Training zeigt ' + await names(grid));
      await page.screenshot({ path: path.join(SHOTS, 'admin-mediathek-ordner.png'), fullPage: false });
      await row('none').click();
      const logo = page.locator('.attachments-browser li.attachment[aria-label="Logo"]');
      (await logo.waitFor({ timeout: 15000 }).then(() => true).catch(() => false)) ? ok('Mediathek: „Ohne Ordner“ zeigt Dateien ohne Ordner') : fail('Mediathek: Logo fehlt in „Ohne Ordner“');
      await logo.dragTo(row(mf.ziel));
      (await logo.waitFor({ state: 'detached', timeout: 10000 }).then(() => true).catch(() => false)) ? ok('Drag & Drop: Datei verschwindet aus „Ohne Ordner“') : fail('Drag & Drop: Datei ist noch da');
      const cnt = ((await row(mf.ziel).locator('.sgnl-mf__count').textContent()) || '').trim();
      cnt === '1' ? ok('Drag & Drop: Zielordner zählt 1 Datei') : fail('Drag & Drop: Zielordner zählt ' + cnt);
      await page.screenshot({ path: path.join(SHOTS, 'admin-mediathek-verschoben.png'), fullPage: false });
      await row(mf.ziel).click();
      (await waitNames(grid, 'Logo')) ? ok('Drag & Drop: Datei liegt im Zielordner') : fail('Zielordner zeigt ' + await names(grid));
      // Neuer Ordner
      await side.locator('.sgnl-mf__new').click();
      await side.locator('.sgnl-mf__input').fill('Neu aus Test');
      await side.locator('.sgnl-mf__input').press('Enter');
      const neu = side.locator('.sgnl-mf__row', { hasText: 'Neu aus Test' });
      (await neu.waitFor({ timeout: 10000 }).then(() => true).catch(() => false)) ? ok('Ordner anlegen') : fail('Ordner anlegen');
      // Ordner per Drag & Drop in „Training“
      await neu.dragTo(row(mf.training));
      const nested = side.locator(`.sgnl-mf__item[data-id="${mf.training}"] .sgnl-mf__sub .sgnl-mf__row`, { hasText: 'Neu aus Test' });
      (await nested.waitFor({ timeout: 10000 }).then(() => true).catch(() => false)) ? ok('Ordner per Drag & Drop in einen anderen Ordner verschoben') : fail('Ordner nicht verschoben');
      // Umbenennen und Löschen über „…“
      await nested.hover();
      await nested.locator('.sgnl-mf__more').click();
      await page.click('.sgnl-mf-menu button[data-op="rename"]');
      await side.locator('.sgnl-mf__input').fill('Umbenannt');
      await side.locator('.sgnl-mf__input').press('Enter');
      const ren = side.locator('.sgnl-mf__row', { hasText: 'Umbenannt' });
      (await ren.waitFor({ timeout: 10000 }).then(() => true).catch(() => false)) ? ok('Ordner umbenennen') : fail('Ordner umbenennen');
      page.once('dialog', d => d.accept());
      await ren.hover();
      await ren.locator('.sgnl-mf__more').click();
      await page.click('.sgnl-mf-menu button[data-op="delete"]');
      (await ren.waitFor({ state: 'detached', timeout: 10000 }).then(() => true).catch(() => false)) ? ok('Ordner löschen') : fail('Ordner löschen');
      // Medienauswahl (wie im Editor)
      await page.evaluate(() => { window.__mf = wp.media({ title: 'Test', multiple: true }); window.__mf.open(); });
      // WordPress öffnet bei einem neuen Nutzer zuerst „Dateien hochladen“ → Reiter „Mediathek“
      const tab = page.locator('.media-modal .media-router .media-menu-item', { hasText: 'Mediathek' });
      if (await tab.count()) { await tab.first().click(); }
      const modal = page.locator('.media-modal .sgnl-mf--modal');
      if (await modal.waitFor({ timeout: 15000 }).then(() => true).catch(() => false)) ok('Medienauswahl: Ordnerbaum links');
      else {
        fail('Medienauswahl: kein Ordnerbaum');
        console.log(JSON.stringify(await page.evaluate(() => ({
          w: window.innerWidth, modals: document.querySelectorAll('.media-modal').length,
          trees: [...document.querySelectorAll('.sgnl-mf--modal')].map(t => ({ parent: t.parentNode && t.parentNode.className, display: getComputedStyle(t).display })),
          browsers: [...document.querySelectorAll('.media-modal .attachments-browser')].map(b => b.className),
          filters: document.querySelectorAll('.media-modal .sgnl-mf-filter').length
        })).catch(e => 'evaluate: ' + e.message)));
        console.log('Fehler bisher: ' + jsErr.join(' | '));
        await page.screenshot({ path: path.join(SHOTS, 'admin-medienauswahl-fehler.png'), fullPage: false });
      }
      await modal.locator(`.sgnl-mf__row[data-folder="${mf.masters}"]`).click();
      (await waitNames('.media-modal .attachments', 'Training-2')) ? ok('Medienauswahl: Ordner filtert die Dateien') : fail('Medienauswahl zeigt ' + await names('.media-modal .attachments'));
      await page.screenshot({ path: path.join(SHOTS, 'admin-medienauswahl-ordner.png'), fullPage: false });
      const urlVorher = page.url();
      await page.evaluate(() => window.__mf.close()).catch(e => console.log('  (Medienauswahl schließen: ' + e.message + ')'));
      await page.waitForTimeout(1500);
      if (page.url() !== urlVorher) console.log('  (Adresse nach dem Schließen: ' + urlVorher + ' → ' + page.url() + ')');
      // Listenansicht
      await page.goto(`${BASE}/wp-admin/upload.php?mode=list&sgnl_ordner=${mf.ziel}`, { waitUntil: 'networkidle' });
      const lrows = await page.$$eval('#the-list tr', r => r.length);
      const act = ((await page.textContent('.sgnl-mf-side .sgnl-mf__row.is-active .sgnl-mf__name')) || '').trim();
      lrows === 1 && act === 'E2E Ziel' ? ok('Listenansicht: nach Ordner gefiltert, Ordner markiert') : fail(`Listenansicht: ${lrows} Zeilen, markiert „${act}“`);
      await page.screenshot({ path: path.join(SHOTS, 'admin-mediathek-liste.png'), fullPage: false });
      await page.locator('#the-list tr').first().dragTo(page.locator('.sgnl-mf-side .sgnl-mf__row[data-folder="none"]'));
      (await page.locator('#the-list tr').first().waitFor({ state: 'detached', timeout: 10000 }).then(() => true).catch(() => false)) ? ok('Listenansicht: Drag & Drop auf „Ohne Ordner“') : fail('Listenansicht: Drag & Drop');
      // Medienauswahl im Block-Editor: Ordner wählen und schließen – der Editor darf dabei nicht neu laden
      await page.goto(`${BASE}/wp-admin/post.php?post=${ids[0]}&action=edit`, { waitUntil: 'domcontentloaded' });
      await page.waitForFunction(() => window.wp && wp.media && wp.data && wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId(), null, { timeout: 60000 });
      await page.evaluate(() => { try { wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false); } catch (e) {} window.__sgnlBleibt = 1; window.__mf = wp.media({ title: 'Test', multiple: true }); window.__mf.open(); });
      const tab2 = page.locator('.media-modal .media-router .media-menu-item', { hasText: 'Mediathek' });
      if (await tab2.count()) { await tab2.first().click(); }
      const modal2 = page.locator('.media-modal .sgnl-mf--modal');
      (await modal2.waitFor({ timeout: 15000 }).then(() => true).catch(() => false)) ? ok('Editor: Medienauswahl mit Ordnerbaum') : fail('Editor: kein Ordnerbaum in der Medienauswahl');
      await modal2.locator(`.sgnl-mf__row[data-folder="${mf.training}"]`).click();
      (await waitNames('.media-modal .attachments', 'Training-1')) ? ok('Editor: Ordner filtert') : fail('Editor: Medienauswahl zeigt ' + await names('.media-modal .attachments'));
      await page.screenshot({ path: path.join(SHOTS, 'editor-medienauswahl-ordner.png'), fullPage: false });
      const zu = await page.evaluate(() => { window.__mf.close(); return true; }).catch(e => 'Fehler: ' + e.message);
      await page.waitForTimeout(2000);
      const bleibt = await page.evaluate(() => window.__sgnlBleibt === 1).catch(() => false);
      zu === true && bleibt ? ok('Editor: Schließen der Medienauswahl lädt den Editor nicht neu') : fail('Editor: Schließen der Medienauswahl lädt neu (' + zu + ')');
      page.off('pageerror', onErr);
      page.off('console', onCon);
      jsErr.length ? fail('Mediathek: JS-Fehler: ' + jsErr.join(' | ')) : ok('Mediathek: keine JS-Fehler');
    }
    // Protokoll (ersetzt Simple History) + Seiten-Cache
    {
      await page.goto(`${BASE}/wp-admin/index.php?page=sgnl-protokoll`, { waitUntil: 'networkidle' });
      const rows = await page.$$eval('.sgnl-log__table tbody tr', r => r.map(x => x.textContent));
      rows.length >= 10 ? ok('Protokoll: ' + rows.length + ' Einträge auf der ersten Seite') : fail('Protokoll: nur ' + rows.length + ' Einträge');
      rows.some(t => /admin hat sich angemeldet/.test(t)) ? ok('Protokoll: Anmeldung aus dem Browser-Test steht drin') : fail('Protokoll: Anmeldung fehlt');
      await page.screenshot({ path: path.join(SHOTS, 'admin-protokoll.png'), fullPage: true });
      await page.goto(`${BASE}/wp-admin/index.php?page=sgnl-protokoll&s=Contact+Form+7`, { waitUntil: 'networkidle' });
      const sh = await page.$$eval('.sgnl-log__table tbody tr', r => r.map(x => x.textContent));
      sh.some(t => /aus Simple History/.test(t) && /auf Version 6\.2\.6 aktualisiert/.test(t)) ? ok('Protokoll: übernommener Simple-History-Eintrag (Suche)') : fail('Protokoll: Simple-History-Eintrag nicht gefunden: ' + sh.join(' | '));
      await page.goto(`${BASE}/wp-admin/index.php?page=sgnl-protokoll`, { waitUntil: 'networkidle' });
      await page.selectOption('#sgnl-log-area', 'anmeldung');
      await Promise.all([page.waitForNavigation(), page.click('.sgnl-log__filters button')]);
      const areas = await page.$$eval('.sgnl-log__table tbody .sgnl-log__area', a => [...new Set(a.map(x => x.textContent.trim()))]);
      areas.length === 1 && areas[0] === 'Anmeldung' ? ok('Protokoll: Filter nach Bereich') : fail('Protokoll-Filter: ' + areas.join(', '));
      const csv = await page.getAttribute('a.button:has-text("CSV")', 'href');
      const res = await page.request.get(csv);
      (res.headers()['content-type'] || '').includes('text/csv') && (await res.text()).includes('Anmeldung') ? ok('Protokoll: CSV-Export') : fail('Protokoll: CSV ' + res.status());
      await page.goto(`${BASE}/wp-admin/index.php`, { waitUntil: 'networkidle' });
      (await page.locator('#sgnl_log_widget .sgnl-log__row').count()) > 0 ? ok('Dashboard: Widget „Protokoll“') : fail('Dashboard: Widget fehlt');
      await page.screenshot({ path: path.join(SHOTS, 'admin-dashboard-protokoll.png'), fullPage: false });
      await page.goto(`${BASE}/wp-admin/options-general.php?page=sgnl-cache`, { waitUntil: 'networkidle' });
      (await page.isChecked('input[name="sgnl_cache_enabled"]')) && (await page.content()).includes(' im Cache.') ? ok('Einstellungen → Seiten-Cache: eingeschaltet, Anzahl sichtbar') : fail('Einstellungen → Seiten-Cache');
      (await page.locator('#wp-admin-bar-sgnl-cache').count()) ? ok('Werkzeugleiste: „Cache leeren“') : fail('Werkzeugleiste: „Cache leeren“ fehlt');
      await page.screenshot({ path: path.join(SHOTS, 'admin-seiten-cache.png'), fullPage: true });
    }
    // Termin-Formular
    await page.goto(`${BASE}/wp-admin/post-new.php?post_type=sgnl_event`, { waitUntil: 'networkidle' });
    (await page.isVisible('#sgnl-ev-start')) ? ok('Termin-Formular öffnet') : fail('Termin-Formular fehlt');
    await page.screenshot({ path: path.join(SHOTS, 'admin-termin-neu.png'), fullPage: true });
    await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_event`, { waitUntil: 'networkidle' });
    await page.screenshot({ path: path.join(SHOTS, 'admin-termine.png'), fullPage: true });
    // Ankündigungen
    await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_announce`, { waitUntil: 'networkidle' });
    // Die Test-Ankündigungen gelten bis 05.12.2026 – danach sind sie (richtigerweise) ausgeblendet
    const annVorbei = new Date().toISOString().slice(0, 10) > '2026-12-05';
    if (annVorbei) {
      (await page.locator('text=abgelaufen').count()) >= 2 ? ok('Ankündigungen: Liste zeigt „abgelaufen“ (Termin vorbei)') : fail('Ankündigungen: Liste');
    } else {
      (await page.locator('text=wird gezeigt').count()) >= 2 ? ok('Ankündigungen: Liste zeigt „wird gezeigt“') : fail('Ankündigungen: Liste');
    }
    await page.screenshot({ path: path.join(SHOTS, 'admin-ankuendigungen.png'), fullPage: true });
    await page.goto(`${BASE}/wp-admin/edit.php?post_type=sgnl_announce&page=sgnl-announcements`, { waitUntil: 'networkidle' });
    await page.screenshot({ path: path.join(SHOTS, 'admin-ankuendigungen-einstellungen.png'), fullPage: true });
    // Startseite: Ankündigungen stehen direkt über den News
    await page.goto(`${BASE}/`, { waitUntil: 'networkidle' });
    const order = await page.evaluate(() => {
      const a = document.getElementById('ankuendigungen'), n = document.getElementById('news');
      return a && n ? n.getBoundingClientRect().top < a.getBoundingClientRect().top && n.nextElementSibling === a : null;
    });
    if (annVorbei && order === null) ok('Startseite: keine Ankündigungen mehr (Termin vorbei) – Reihenfolge nicht prüfbar');
    else order ? ok('Startseite: Ankündigungen direkt unter den News') : fail('Startseite: Ankündigungen nicht direkt unter den News (' + order + ')');
    const sec = page.locator('#ankuendigungen');
    if (await sec.count()) { await sec.screenshot({ path: path.join(SHOTS, 'ankuendigungen-desktop.png') }); }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${BASE}/`, { waitUntil: 'networkidle' });
    if (await sec.count()) { await sec.screenshot({ path: path.join(SHOTS, 'ankuendigungen-handy.png') }); }
    await page.setViewportSize({ width: 1400, height: 900 });
    await page.close();
  }

  await browser.close();
  console.log(failed ? `\n${failed} Browser-Prüfungen fehlgeschlagen` : '\nAlle Browser-Prüfungen bestanden');
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
