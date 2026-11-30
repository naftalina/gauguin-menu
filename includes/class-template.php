<?php
if (!defined('ABSPATH')) exit;

/**
 * Registra un template di pagina ("Gauguin Menu") selezionabile dall'editor
 * di WordPress e, per le pagine che lo usano, serve l'app del menù compilata
 * (client React statico) come documento standalone, senza header/footer del tema.
 */
class GXM_Template {

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_filter('theme_page_templates', [$this, 'register_choice']);
        add_filter('template_include', [$this, 'maybe_render'], 99);
    }

    public function register_choice($templates) {
        $templates[GXM_TEMPLATE_SLUG] = 'Gauguin Menu';
        return $templates;
    }

    private function page_uses_template() {
        if (!is_page()) return false;
        $id = get_queried_object_id();
        return get_post_meta($id, '_wp_page_template', true) === GXM_TEMPLATE_SLUG;
    }

    public function maybe_render($template) {
        if (!$this->page_uses_template()) {
            return $template;
        }

        $html = @file_get_contents(GXM_DIR . 'public/index.html');
        if ($html === false) {
            // Fallback difensivo: se il build manca, non rompere la pagina.
            return $template;
        }

        // Resilienza: se il plugin non è nel percorso standard, riallineiamo il
        // base degli asset nell'HTML al percorso reale di questa installazione.
        $real_base = trailingslashit(plugins_url('public', GXM_FILE));
        if ($real_base !== GXM_BUILD_BASE) {
            $html = str_replace(GXM_BUILD_BASE, $real_base, $html);
        }

        // Cache-busting degli asset con `?v=<versione>`: così NON serve più
        // rinominare i file del bundle ad ogni release. Rinominarli è stato un
        // errore: le pagine full-page-cachate (WP Fastest Cache) puntavano al
        // vecchio nome ormai cancellato → 404 sul JS → pagina bianca. I nomi
        // file restano stabili, è la query a forzare l'aggiornamento del browser.
        $html = str_replace(
            ['.js"', '.css"'],
            ['.js?v=' . GXM_VERSION . '"', '.css?v=' . GXM_VERSION . '"'],
            $html
        );

        // L'index.html del build e' statico e non conosce l'URL della pagina:
        // canonical e og:url/og:image li aggiungo qui, altrimenti i crawler
        // (e le anteprime social) non sanno a quale indirizzo appartiene il menu.
        $page_url = get_permalink(get_queried_object_id());
        if ($page_url) {
            $head  = '<link rel="canonical" href="' . esc_url($page_url) . '">' . "\n";
            $head .= '<meta property="og:url" content="' . esc_url($page_url) . '">' . "\n";
            if (function_exists('get_site_icon_url') && get_site_icon_url()) {
                $head .= '<meta property="og:image" content="' . esc_url(get_site_icon_url()) . '">' . "\n";
            }
            $head .= '<meta name="twitter:card" content="summary_large_image">' . "\n";
            $html = str_replace('</head>', $head . '</head>', $html);
        }

        // Inietta l'URL REST degli override (prezzi/esaurito) prima dell'app.
        $inline = '<script>window.GXM_OVERRIDES_URL=' .
            wp_json_encode(esc_url_raw(rest_url('gauguin-menu/v1/overrides'))) .
            ';</script>';
        // Invito al sondaggio "E adesso?" (plugin ordini, /e-adesso/): stessa
        // striscia della home, in cima a tutto.
        $inline .= $this->survey_strip();
        // Feste di fine anno (plugin ordini, 1 dicembre – 6 gennaio): mentre
        // e' visibile nasconde da sola la striscia del sondaggio.
        if (function_exists('gauguin_festive_strip_html')) $inline .= gauguin_festive_strip_html();
        // Avviso ferie: date e testo arrivano dal plugin ordini (pannello
        // Impostazioni → Ferie), unica fonte per sito, ordini e menu.
        $inline .= $this->vacation_notice();
        // Traccia dei 30 anni: striscia "Dal 1996 · N anni di passione",
        // iniettata fuori da #root, così
        // non serve ricompilare l'app React. Vedi plugin gauguin-30anni.
        $inline .= $this->anniv_promo();
        // Allergeni: numeri sotto ogni piatto + pulsante con la legenda dei 14
        // (pannello Menu Gauguin → Allergeni). Fuori da #root, come la striscia.
        $inline .= GXM_Allergeni::public_html();
        // GEO / dati strutturati: il menù in JSON-LD (schema.org Menu) piu' una
        // copia testuale in <noscript>. Senza questi, per un crawler che non
        // esegue JavaScript la pagina era solo un <div id="root"> vuoto.
        $inline .= $this->menu_jsonld();
        $inline .= $this->menu_noscript();
        // Link diretti a una categoria (/menu/#category-birre, dalla home): la
        // sezione la disegna React dopo il caricamento, quindi il browser non
        // la trova e resta in cima. Aspettiamo la sezione e ci scorriamo con lo
        // stesso scarto (80px, barra categorie) dei pulsanti del menu.
        $inline .= '<script>(function(){var h=location.hash;'
            . 'if(!/^#category-[a-z0-9-]+$/.test(h))return;'
            . 'if("scrollRestoration" in history)history.scrollRestoration="manual";'
            . 'var id=h.slice(1),t0=Date.now();'
            . 'function y(e){return e.getBoundingClientRect().top+window.scrollY-80;}'
            . 'function go(){var e=document.getElementById(id);'
            . 'if(!e){if(Date.now()-t0<6000)setTimeout(go,100);return;}'
            . 'window.scrollTo(0,y(e));setTimeout(function(){window.scrollTo(0,y(e));},400);}'
            . 'go();})();</script>';
        $html = str_replace('<div id="root"></div>', $inline . '<div id="root"></div>', $html);

        // La pagina è renderizzata al volo (promo/override dinamici): NON deve
        // essere messa in full-page cache, altrimenti può servire riferimenti
        // agli asset ormai stale. Best-effort verso i plugin di cache. La regola
        // definitiva resta escludere /menu/ nelle impostazioni di WP Fastest Cache.
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }

    /**
     * Avviso "chiusi per ferie" in cima al menù, se il plugin ordini ne ha uno
     * attivo. Lo script lo toglie dopo l'ultimo giorno di ferie anche se la
     * pagina arrivasse da una cache vecchia.
     */
    private function vacation_notice() {
        if (!function_exists('gauguin_vacation_notice')) return '';
        $n = gauguin_vacation_notice();
        if (!$n) return '';
        ob_start();
        ?>
<style id="gxm-vac-css">
.gxm-vac{padding:14px 18px;background:#6E1120;color:#FBF4E6;font-family:'Inter',system-ui,-apple-system,sans-serif;text-align:center;line-height:1.4;position:relative;z-index:7;border-bottom:3px solid #E0A128}
.gxm-vac-title{font-size:17px;font-weight:800;color:#F4C862;margin:0 0 3px}
.gxm-vac-text{font-size:14px;max-width:560px;margin:0 auto}
</style>
<div class="gxm-vac" id="gxm-vac" role="status">
  <div class="gxm-vac-title"><?php echo esc_html($n['title']); ?></div>
  <div class="gxm-vac-text"><?php echo esc_html($n['text']); ?></div>
</div>
<script>
(function(){
  var d=new Date(),p=function(n){return(n<10?'0':'')+n};
  if(d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())><?php echo wp_json_encode($n['to']); ?>){
    var e=document.getElementById('gxm-vac'); if(e) e.remove();
  }
})();
</script>
<?php
        return ob_get_clean();
    }

    /**
     * Traccia dei 30 anni (dopo la festa del 2/11/2026): una striscia sobria
     * in cima al menù, "Dal 1996 · N anni di passione". N è calcolato qui
     * (scatta ogni 2 novembre), così il testo non invecchia mai. La pagina
     * non va in cache (DONOTCACHEPAGE), quindi il conto è sempre aggiornato.
     */
    /**
     * Striscia del sondaggio "E adesso?", uguale a quella della home: testo e
     * indirizzo arrivano dal plugin ordini (Gauguin_Survey), così se il
     * sondaggio sparisce da lì sparisce anche dal menù. La X la chiude per 30
     * giorni con la stessa chiave della home: chiusa una volta, chiusa ovunque.
     */
    private function survey_strip() {
        if (!class_exists('Gauguin_Survey') || !defined('Gauguin_Survey::INVITE_TEXT')) return '';
        ob_start();
        ?>
<style id="gxm-strip-css">
.gxm-strip{position:relative;z-index:8;display:flex;align-items:stretch;height:36px;background:#9E152A;color:#fff;font:600 14px/36px 'Inter',system-ui,-apple-system,sans-serif;letter-spacing:normal}
.gxm-strip a{flex:1 1 auto;min-width:0;display:block;padding:0 0 0 40px;color:#fff;text-decoration:none;text-align:center;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.gxm-strip a:hover{text-decoration:underline}
.gxm-strip button{flex:0 0 40px;width:40px;margin:0;padding:0;border:0;background:transparent;color:#fff;font:400 22px/1 system-ui,-apple-system,sans-serif;cursor:pointer}
.gxm-strip button:hover{background:rgba(0,0,0,.12)}
.gxm-strip :focus-visible{outline:2px solid #fff;outline-offset:-3px}
@media (max-width:600px){.gxm-strip a{padding-left:12px;font-size:clamp(11px,3.45vw,14px)}}
</style>
<div class="gxm-strip" id="gxm-strip" role="region" aria-label="Sondaggio">
  <a href="<?php echo esc_url(Gauguin_Survey::page_url()); ?>"><?php echo esc_html(Gauguin_Survey::INVITE_TEXT); ?></a>
  <button type="button" aria-label="Chiudi">×</button>
</div>
<script>
(function(){
  var K='gauguin_strip_sondaggio_chiusa',D=30*864e5,el=document.getElementById('gxm-strip');
  if(!el)return;
  try{var t=+localStorage.getItem(K);if(t&&Date.now()-t<D){el.parentNode.removeChild(el);return;}}catch(e){}
  el.querySelector('button').addEventListener('click',function(){
    try{localStorage.setItem(K,String(Date.now()));}catch(e){}
    el.parentNode.removeChild(el);
  });
})();
</script>
<?php
        return ob_get_clean();
    }

    private function anniv_promo() {
        $tz  = wp_timezone();
        $now = new DateTime('now', $tz);
        $y   = (int) $now->format('Y');
        $anni = $y - 1996;
        if ($now < new DateTime($y . '-11-02 00:00:00', $tz)) $anni--;
        ob_start();
        ?>
<style id="gxm-anniv-css">
.gxm-anniv{padding:8px 16px;background:#6E1120;color:#F4C862;font-family:'Inter',system-ui,-apple-system,sans-serif;font-size:13px;font-weight:600;letter-spacing:.04em;line-height:1.3;text-align:center;position:relative;z-index:6;border-bottom:1px solid rgba(244,200,98,.35)}
.gxm-anniv span{color:#FBF4E6;font-weight:500}
</style>
<div class="gxm-anniv" id="gxm-anniv">Dal 1996 <span>· <?php echo (int) $anni; ?> anni di passione</span></div>
<?php
        return ob_get_clean();
    }
    /**
     * Menù completo (categorie + voci) con gli override del pannello prezzi
     * già applicati. Stessa fonte dati che usa il client React, così il testo
     * servito ai crawler non può divergere da quello che vede l'utente.
     */
    private function menu_data() {
        $raw = @file_get_contents(GXM_DIR . 'menu-index.json');
        if ($raw === false) return [];
        $cats = json_decode($raw, true);
        if (!is_array($cats)) return [];

        $ov = get_option('gxm_overrides', []);
        if (!is_array($ov)) $ov = [];

        foreach ($cats as &$cat) {
            if (empty($cat['items']) || !is_array($cat['items'])) continue;
            foreach ($cat['items'] as &$it) {
                $id = (string) ($it['id'] ?? '');
                if ($id === '' || empty($ov[$id]) || !is_array($ov[$id])) continue;
                $o = $ov[$id];
                if (isset($o['price']) && $o['price'] !== '')     $it['price']     = $o['price'];
                if (isset($o['priceMaxi']) && $o['priceMaxi'] !== '') $it['priceMaxi'] = $o['priceMaxi'];
                $it['soldOut'] = !empty($o['soldOut']);
            }
            unset($it);
        }
        unset($cat);
        return $cats;
    }

    /** "10.00" => "10,00 €" (formato italiano, come nel client). */
    private function fmt_price($v) {
        $v = trim((string) $v);
        if ($v === '' || !is_numeric($v)) return '';
        return number_format((float) $v, 2, ',', '.') . ' €';
    }

    /**
     * JSON-LD schema.org "Menu": è il canale che leggono davvero i motori
     * generativi (ChatGPT, Perplexity, Google AI Overviews) e le rich card di
     * Google. Prima di questo, per un crawler la pagina /menu/ era un
     * <div id="root"></div> vuoto: 184 piatti che non esistevano.
     */
    private function menu_jsonld() {
        $cats = $this->menu_data();
        if (!$cats) return '';

        $sections = [];
        foreach ($cats as $cat) {
            if (empty($cat['items']) || !is_array($cat['items'])) continue;

            $items = [];
            foreach ($cat['items'] as $it) {
                // Le righe "isHeader" sono separatori grafici, non piatti.
                if (!empty($it['isHeader'])) continue;
                $name = trim((string) ($it['name'] ?? ''));
                if ($name === '') continue;

                $entry = ['@type' => 'MenuItem', 'name' => $name];

                $offers = [];
                $price = trim((string) ($it['price'] ?? ''));
                if (is_numeric($price)) {
                    $offer = [
                        '@type'        => 'Offer',
                        'price'        => number_format((float) $price, 2, '.', ''),
                        'priceCurrency'=> 'EUR',
                    ];
                    // priceUnit ("cad.") = il prezzo è al pezzo, non a porzione.
                    $unit = trim((string) ($it['priceUnit'] ?? ''));
                    if ($unit !== '') $offer['description'] = $unit;
                    if (!empty($it['soldOut'])) {
                        $offer['availability'] = 'https://schema.org/SoldOut';
                    }
                    $offers[] = $offer;
                }
                // Formato maxi (pizze): seconda Offer, non un piatto separato.
                $maxi = trim((string) ($it['priceMaxi'] ?? ''));
                if (is_numeric($maxi)) {
                    $offers[] = [
                        '@type'        => 'Offer',
                        'name'         => 'Maxi',
                        'price'        => number_format((float) $maxi, 2, '.', ''),
                        'priceCurrency'=> 'EUR',
                    ];
                }
                if ($offers) $entry['offers'] = count($offers) === 1 ? $offers[0] : $offers;

                $items[] = $entry;
            }
            if (!$items) continue;

            $sections[] = [
                '@type'          => 'MenuSection',
                'name'           => (string) ($cat['name'] ?? ''),
                'hasMenuItem'    => $items,
            ];
        }
        if (!$sections) return '';

        $schema = [
            '@context'    => 'https://schema.org',
            '@type'       => 'Menu',
            '@id'         => home_url('/menu/#menu'),
            'name'        => 'Menu Gauguin Pizzeria Birreria',
            'inLanguage'  => 'it-IT',
            'url'         => get_permalink(get_queried_object_id()),
            // Ricollega il menù alla scheda Restaurant emessa dal plugin 30 anni.
            'isPartOf'    => ['@type' => 'Restaurant', '@id' => home_url('/#restaurant')],
            'hasMenuSection' => $sections,
        ];

        return "\n" . '<script type="application/ld+json">'
            . wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . '</script>' . "\n";
    }

    /**
     * Copia testuale del menù dentro <noscript>. Serve a chi naviga senza JS e
     * ai crawler che non eseguono JavaScript. Volutamente in <noscript> e non
     * dentro #root: iniettarlo nel contenitore di React farebbe lampeggiare il
     * menù grezzo prima del mount, e il 90% del traffico è da smartphone.
     */
    private function menu_noscript() {
        $cats = $this->menu_data();
        if (!$cats) return '';

        $out  = '<noscript><div class="gxm-nojs">';
        $out .= '<h1>Menu Gauguin Pizzeria Birreria — Alba Adriatica</h1>';
        foreach ($cats as $cat) {
            if (empty($cat['items']) || !is_array($cat['items'])) continue;
            $out .= '<h2>' . esc_html((string) ($cat['name'] ?? '')) . '</h2><ul>';
            foreach ($cat['items'] as $it) {
                $name = trim((string) ($it['name'] ?? ''));
                if ($name === '') continue;
                if (!empty($it['isHeader'])) {
                    $out .= '<li><strong>' . esc_html($name) . '</strong></li>';
                    continue;
                }
                $line  = esc_html($name);
                $price = $this->fmt_price($it['price'] ?? '');
                $maxi  = $this->fmt_price($it['priceMaxi'] ?? '');
                $unit  = trim((string) ($it['priceUnit'] ?? ''));
                if ($price !== '') {
                    $line .= ' — ' . esc_html($price);
                    if ($unit !== '') $line .= ' ' . esc_html($unit);
                }
                if ($maxi !== '') $line .= ' (maxi ' . esc_html($maxi) . ')';
                if (!empty($it['soldOut'])) $line .= ' — esaurito';
                $out .= '<li>' . $line . '</li>';
            }
            $out .= '</ul>';
        }
        $out .= '</div></noscript>';
        return $out;
    }

}
