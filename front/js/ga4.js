// Google Analytics 4, un singur script pentru toate temele; pornit doar când gazda a pus un ID de măsurare
// (bannerul #pg-ga4 e pus de nucleu doar atunci).
//  - Cookie-ul `pg_ga`: 1 = „Accept”, 0 = „Refuz” (6 luni). Fără el, bannerul se arată și nimic nu pleacă spre Google.
//  - Consent Mode v2: `default` pe „denied” înainte de orice; gtag.js se încarcă abia după „Accept” (un singur acord pentru
//    statistici și pentru măsurarea reclamelor Google.3): analytics_storage, ad_storage și ad_user_data devin „granted”,
//    ad_personalization rămâne „denied” (fără personalizarea reclamelor). Google Ads atribuie rezervarea campaniei din
//    parametrul gclid (cookie-urile _gcl_*) și importă conversia din GA4.
//  - Conversia `purchase`: doar pe pagina unei comenzi cu card confirmată, după „Accept”; serverul o dă o singură dată
//    (POST pe adresa din marcajul [data-ga4-achizitie], cu jetonul CSRF), deci reîncărcarea nu o mai repetă.
//  - „Cookie-uri” din subsol (ancora paginii de confidențialitate) redeschide bannerul, ca alegerea să se poată schimba.
const baner = document.getElementById('pg-ga4');

if (baner) {
  const ID = baner.dataset.ga4Id || '';
  const COOKIE = baner.dataset.ga4Cookie || 'pg_ga';
  const ANCORA = baner.dataset.ga4Ancora || 'cookie-uri';
  const FORMAT = /^G-[A-Z0-9]{6,16}$/;
  const SCRIPT = 'https://www.googletagmanager.com/gtag/js?id=';
  let incarcat = false;

  const citeste = () => {
    const m = document.cookie.match(new RegExp(`(?:^|; )${COOKIE}=([01])`));
    return m ? m[1] : null;
  };
  const scrie = (v) => {
    const sigur = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${COOKIE}=${v}; Max-Age=${180 * 86400}; Path=/; SameSite=Lax${sigur}`;
  };
  const stergeGoogle = () => {
    // Cookie-urile Google ale acestui domeniu (_ga, _ga_*, _gcl_*, _gac_*), după „Refuz”.
    document.cookie.split('; ').forEach((c) => {
      const n = c.split('=')[0];
      if (n === '_ga' || n.startsWith('_ga_') || n.startsWith('_gcl_') || n.startsWith('_gac_')) document.cookie = `${n}=; Max-Age=0; Path=/`;
    });
  };

  window.dataLayer = window.dataLayer || [];
  function gtag() { window.dataLayer.push(arguments); } // eslint-disable-line prefer-rest-params
  window.gtag = window.gtag || gtag;
  gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' });

  const incarca = () => {
    if (incarcat || !FORMAT.test(ID)) return;
    incarcat = true;
    gtag('consent', 'update', { analytics_storage: 'granted', ad_storage: 'granted', ad_user_data: 'granted', ad_personalization: 'denied' });
    gtag('js', new Date());
    gtag('config', ID, { allow_ad_personalization_signals: false });
    const url = SCRIPT + encodeURIComponent(ID);
    let sursa = url;
    // Paginile de rezervare cer Trusted Types: politica lasă doar adresa gtag.js a ID-ului site-ului.
    if (window.trustedTypes && window.trustedTypes.createPolicy) {
      const politica = window.trustedTypes.createPolicy('cazo-ga4', { createScriptURL: (u) => (u === url ? u : '') });
      sursa = politica.createScriptURL(url);
    }
    const s = document.createElement('script');
    s.async = true;
    s.src = sursa;
    document.head.append(s);
  };

  const achizitie = async () => {
    const el = document.querySelector('[data-ga4-achizitie]');
    if (!el || citeste() !== '1') return;
    try {
      const r = await fetch(el.dataset.url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF': el.dataset.csrf || '' } });
      const j = await r.json();
      if (j && j.trimite) gtag('event', 'purchase', { transaction_id: j.transaction_id, value: j.value, currency: j.currency });
    } catch (e) {
      // Fără răspuns: conversia nu pleacă; serverul nu a marcat-o decât dacă a răspuns.
    }
  };

  const inaltime = () => {
    document.documentElement.style.setProperty('--pg-ga4-inaltime', baner.hidden ? '0px' : `${baner.offsetHeight}px`);
  };
  const arata = () => { baner.hidden = false; inaltime(); };
  const ascunde = () => { baner.hidden = true; inaltime(); };

  const alege = (v) => {
    scrie(v);
    ascunde();
    if (v === '1') {
      incarca();
      achizitie();
    } else {
      if (incarcat) gtag('consent', 'update', { analytics_storage: 'denied', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' });
      stergeGoogle();
    }
  };

  baner.querySelectorAll('[data-ga4-alege]').forEach((b) => b.addEventListener('click', () => alege(b.dataset.ga4Alege)));
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !baner.hidden && baner.contains(document.activeElement)) ascunde();
  });
  window.addEventListener('resize', inaltime);

  // „Cookie-uri” din subsol: pe pagina de confidențialitate (ancora din adresă) sau la clic pe link, bannerul revine.
  const deschideLaAncora = () => { if (location.hash === `#${ANCORA}`) arata(); };
  window.addEventListener('hashchange', deschideLaAncora);
  document.addEventListener('click', (e) => {
    const a = e.target instanceof Element ? e.target.closest('a[href]') : null;
    if (a && !baner.contains(a) && a.getAttribute('href').endsWith(`#${ANCORA}`) && a.pathname === location.pathname) arata();
  });

  const ales = citeste();
  if (ales === '1') {
    incarca();
    achizitie();
  } else if (ales === null) {
    arata();
  }
  deschideLaAncora();
}
