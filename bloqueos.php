<?php
declare(strict_types=1);

/* =====================================================================
 *  BLOQUEOS DE MANTENIMIENTO · HOTEL
 *  Un único archivo (PHP + HTML + CSS + JavaScript) con dos vistas:
 *    bloqueos.php                    → vista de un día (por defecto, hoy)
 *    bloqueos.php?vista=calendario   → calendario: filas = habitaciones,
 *                                      columnas = días (15 visibles, infinito)
 *
 *  Los datos se guardan en habitaciones.xml (misma carpeta). Cada habitación
 *  tiene registros por fecha; un día sin registro propio hereda el último
 *  registro anterior. Si el XML no existe se crea solo; si es de la versión
 *  antigua (sin fechas) se convierte automáticamente.
 *
 *  Requisitos: PHP 8.0+ con la extensión DOM y permiso de escritura del
 *  servidor web sobre la carpeta / el archivo habitaciones.xml.
 * ===================================================================== */

/* ---------------------------- CONFIGURACIÓN --------------------------- */
const XML_FILE           = __DIR__ . '/habitaciones.xml';
const PLANTAS            = 18;
const TOTAL_HABITACIONES = 256;   // se reparten lo más uniformemente posible
const ESTADOS            = ['bloqueada', 'urgente', 'libre'];

// Tareas de mantenimiento (id estable, nombre, nombre corto para el recuadro, icono)
const TAREAS = [
    ['id' => 'espejo',         'nombre' => 'Espejo',         'corto' => 'Espejo',   'icono' => '🪞'],
    ['id' => 'mobiliario',     'nombre' => 'Mobiliario',     'corto' => 'Mobil.',   'icono' => '🛋️'],
    ['id' => 'moqueta',        'nombre' => 'Moqueta',        'corto' => 'Moqueta',  'icono' => '🔄'],
    ['id' => 'olores',         'nombre' => 'Olores',         'corto' => 'Olores',   'icono' => '♻️'],
    ['id' => 'pared_vescom',   'nombre' => 'Pared/Vescom',   'corto' => 'Pared',    'icono' => '🧱'],
    ['id' => 'pintura',        'nombre' => 'Pintura',        'corto' => 'Pintura',  'icono' => '🖌️'],
    ['id' => 'cristal_roto',   'nombre' => 'Cristal Roto',   'corto' => 'Cristal',  'icono' => '💥'],
    ['id' => 'moho',           'nombre' => 'Moho',           'corto' => 'Moho',     'icono' => '🚿'],
    ['id' => 'techo_goteras',  'nombre' => 'Techo/Goteras',  'corto' => 'Goteras',  'icono' => '💧'],
    ['id' => 'mampara_ducha',  'nombre' => 'Mampara Ducha',  'corto' => 'Mampara',  'icono' => '🌊'],
    ['id' => 'pintura_plato',  'nombre' => 'Pintura Plato',  'corto' => 'P.Plato',  'icono' => '🖌️'],
    ['id' => 'albanileria',    'nombre' => 'Albañilería',    'corto' => 'Albañ.',   'icono' => '🔨'],
];

/* ------------------------------ UTILIDADES ---------------------------- */
function habitacionesPorPlanta(): array
{
    $base  = intdiv(TOTAL_HABITACIONES, PLANTAS);
    $extra = TOTAL_HABITACIONES % PLANTAS;
    $res   = [];
    for ($p = 1; $p <= PLANTAS; $p++) {
        $res[$p] = $base + ($p <= $extra ? 1 : 0);
    }
    return $res;
}

function responderJson(int $codigo, array $datos): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function crearTareaXml(DOMDocument $dom, string $id, bool $pendiente, string $ultima): DOMElement
{
    $t = $dom->createElement('tarea');
    $t->setAttribute('id', $id);
    $t->setAttribute('pendiente', $pendiente ? '1' : '0');
    $t->setAttribute('ultima', $ultima);
    return $t;
}

function crearXmlInicial(): string
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;
    $hotel = $dom->createElement('hotel');
    $dom->appendChild($hotel);

    foreach (habitacionesPorPlanta() as $planta => $cuantas) {
        for ($i = 1; $i <= $cuantas; $i++) {
            $h = $dom->createElement('habitacion');
            $h->setAttribute('numero', (string)($planta * 100 + $i));
            $h->setAttribute('planta', (string)$planta);
            $hotel->appendChild($h);
        }
    }
    return $dom->saveXML();
}

// Convierte el XML de la versión antigua (estado y tareas colgando de la habitación,
// sin fechas) al formato por días: lo que había pasa a ser el registro de hoy.
function migrarXmlAntiguo(): void
{
    $fp = @fopen(XML_FILE, 'c+b');
    if (!$fp) {
        return;
    }
    flock($fp, LOCK_EX);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->preserveWhiteSpace = false;
    $dom->formatOutput = true;
    if ($dom->loadXML((string)stream_get_contents($fp))) {
        $hoy = date('Y-m-d');
        foreach (iterator_to_array($dom->getElementsByTagName('habitacion')) as $h) {
            if (!$h->hasAttribute('bloqueada')) {
                continue;
            }
            $estado = $h->getAttribute('bloqueada') === '1' ? 'bloqueada' : ($h->getAttribute('urgente') === '1' ? 'urgente' : 'libre');
            $guardar = [];
            foreach (iterator_to_array($h->getElementsByTagName('tarea')) as $t) {
                $h->removeChild($t);
                if ($t->getAttribute('pendiente') === '1' || $t->getAttribute('ultima') !== '') {
                    $guardar[] = $t;
                }
            }
            $h->removeAttribute('bloqueada');
            $h->removeAttribute('urgente');
            if ($estado !== 'libre' || $guardar) {
                $dia = $dom->createElement('dia');
                $dia->setAttribute('fecha', $hoy);
                $dia->setAttribute('estado', $estado);
                foreach ($guardar as $t) {
                    $dia->appendChild($t);
                }
                $h->appendChild($dia);
            }
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $dom->saveXML());
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
}

function asegurarXml(): void
{
    if (!file_exists(XML_FILE)) {
        if (@file_put_contents(XML_FILE, crearXmlInicial(), LOCK_EX) === false) {
            responderJson(500, ['ok' => false, 'error' => 'No se puede crear habitaciones.xml: revisa los permisos de escritura de la carpeta.']);
        }
        return;
    }
    $contenido = (string)@file_get_contents(XML_FILE);
    if (strpos($contenido, ' bloqueada="') !== false) {
        migrarXmlAntiguo();
    }
}

function fechaValida(string $s): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && $s >= '2000-01-01' && $s <= '2100-12-31';
}

/* -------------------------------- API --------------------------------- */
$accion = $_GET['accion'] ?? '';

// Lectura: devuelve el XML tal cual
if ($accion === 'datos') {
    asegurarXml();
    $fp = @fopen(XML_FILE, 'rb');
    if (!$fp) {
        responderJson(500, ['ok' => false, 'error' => 'No se puede leer habitaciones.xml.']);
    }
    flock($fp, LOCK_SH);
    $xml = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: no-store');
    echo $xml;
    exit;
}

// Escritura: guarda el registro de una habitación en una fecha (con bloqueo de fichero)
if ($accion === 'guardar' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    asegurarXml();

    $d = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($d)) {
        responderJson(400, ['ok' => false, 'error' => 'Datos no válidos.']);
    }
    $numero = (string)($d['numero'] ?? '');
    if (!preg_match('/^\d{3,4}$/', $numero)) {
        responderJson(400, ['ok' => false, 'error' => 'Número de habitación no válido.']);
    }
    $fecha = (string)($d['fecha'] ?? '');
    if (!fechaValida($fecha)) {
        responderJson(400, ['ok' => false, 'error' => 'Fecha no válida.']);
    }
    $estado = (string)($d['estado'] ?? '');
    if (!in_array($estado, ESTADOS, true)) {
        responderJson(400, ['ok' => false, 'error' => 'Estado no válido.']);
    }
    $tareasIn = is_array($d['tareas'] ?? null) ? $d['tareas'] : [];
    $idsValidos = array_column(TAREAS, 'id');
    foreach ($tareasIn as $id => $t) {
        $ultima = is_array($t) ? (string)($t['ultima'] ?? '') : '';
        if (!is_array($t) || !in_array($id, $idsValidos, true) || ($ultima !== '' && !fechaValida($ultima))) {
            responderJson(400, ['ok' => false, 'error' => 'Tarea o fecha de tarea no válida.']);
        }
    }

    $fp = @fopen(XML_FILE, 'c+b');
    if (!$fp) {
        responderJson(500, ['ok' => false, 'error' => 'No se puede abrir habitaciones.xml para escribir.']);
    }
    flock($fp, LOCK_EX);

    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->preserveWhiteSpace = false;
    $dom->formatOutput = true;
    if (!$dom->loadXML((string)stream_get_contents($fp))) {
        flock($fp, LOCK_UN);
        fclose($fp);
        responderJson(500, ['ok' => false, 'error' => 'habitaciones.xml está dañado.']);
    }

    $xp   = new DOMXPath($dom);
    $nodo = $xp->query('/hotel/habitacion[@numero="' . $numero . '"]')->item(0);
    if (!$nodo instanceof DOMElement) {
        flock($fp, LOCK_UN);
        fclose($fp);
        responderJson(404, ['ok' => false, 'error' => 'La habitación no existe.']);
    }

    // Busca el registro de ese día; si no existe lo crea manteniendo el orden por fecha
    $dia = null;
    $siguiente = null;
    foreach ($nodo->getElementsByTagName('dia') as $x) {
        $f = $x->getAttribute('fecha');
        if ($f === $fecha) {
            $dia = $x;
            break;
        }
        if ($f > $fecha && $siguiente === null) {
            $siguiente = $x;
        }
    }
    if (!$dia instanceof DOMElement) {
        $dia = $dom->createElement('dia');
        $dia->setAttribute('fecha', $fecha);
        if ($siguiente !== null) {
            $nodo->insertBefore($dia, $siguiente);
        } else {
            $nodo->appendChild($dia);
        }
    }
    $dia->setAttribute('estado', $estado);
    while ($dia->firstChild) {
        $dia->removeChild($dia->firstChild);
    }
    // Solo se guardan las tareas con algo que contar (pendientes o con fecha)
    foreach (TAREAS as $t) {
        $x = $tareasIn[$t['id']] ?? null;
        if (!is_array($x)) {
            continue;
        }
        $pend = !empty($x['pendiente']);
        $ult  = (string)($x['ultima'] ?? '');
        if ($pend || $ult !== '') {
            $dia->appendChild(crearTareaXml($dom, $t['id'], $pend, $ult));
        }
    }

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $dom->saveXML());
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    responderJson(200, ['ok' => true]);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Bloqueos de mantenimiento</title>
<style>
/* Panel de hotel: cabecera fija con vistas y filtros; plantas en filas (día) o habitaciones x días (calendario) */
:root{
  --bg:#f1f3f5; --surface:#ffffff; --ink:#1d2430; --mut:#667085; --line:#e2e6eb;
  --red:#d32f2f; --yel:#f9b928; --grn:#5fb86a;
  --on-red:#ffffff; --on-yel:#2b2100; --on-grn:#0b2d10;
  --chip:rgba(0,0,0,.14); --chip-red:rgba(255,255,255,.25);
  --soft:#eef0f3; --pend:#fff1f1; --inv-bg:#1d2430; --inv-fg:#ffffff;
  --done:#2e7d32; --need:#c62828; --warn:#b45309; --toast:#7f1d1d; --scrim:rgba(0,0,0,.5);
  --font:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
  --mono:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
}
@media (prefers-color-scheme: dark){
  :root:not([data-theme="light"]){
    --bg:#12151a; --surface:#1b2028; --ink:#e6e9ee; --mut:#9aa3b0; --line:#2c333d;
    --red:#d84545; --yel:#f2b21f; --grn:#4caf5a;
    --chip:rgba(0,0,0,.18); --chip-red:rgba(255,255,255,.25);
    --soft:#262c35; --pend:#2d1a1c; --inv-bg:#e6e9ee; --inv-fg:#12151a;
    --done:#388e3c; --need:#ef5350; --warn:#f59e0b; --toast:#b91c1c; --scrim:rgba(0,0,0,.65);
    color-scheme:dark;
  }
}
:root[data-theme="dark"]{
  --bg:#12151a; --surface:#1b2028; --ink:#e6e9ee; --mut:#9aa3b0; --line:#2c333d;
  --red:#d84545; --yel:#f2b21f; --grn:#4caf5a;
  --chip:rgba(0,0,0,.18); --chip-red:rgba(255,255,255,.25);
  --soft:#262c35; --pend:#2d1a1c; --inv-bg:#e6e9ee; --inv-fg:#12151a;
  --done:#388e3c; --need:#ef5350; --warn:#f59e0b; --toast:#b91c1c; --scrim:rgba(0,0,0,.65);
  color-scheme:dark;
}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{margin:0;font:15px/1.4 var(--font);background:var(--bg);color:var(--ink)}
body::before{content:"";position:fixed;inset:0 0 auto;height:env(safe-area-inset-top,0px);background:var(--surface);z-index:30}
[hidden]{display:none!important}
button{color:inherit}
:focus-visible{outline:2px solid var(--inv-bg);outline-offset:2px}

/* Cabecera */
.top{position:sticky;top:env(safe-area-inset-top,0px);z-index:20;background:var(--surface);border-bottom:1px solid var(--line);padding-block:10px;padding-left:max(16px,env(safe-area-inset-left,0px));padding-right:max(16px,env(safe-area-inset-right,0px))}
.top-row{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 12px}
h1{font-size:1.1rem;margin:0;text-wrap:balance}
.save{font-size:.8rem;color:var(--mut);white-space:nowrap}
.save.err{color:var(--red);font-weight:600}
.tabs{display:flex;gap:4px}
.tabs a{padding:6px 14px;border-radius:999px;font-size:.85rem;text-decoration:none;color:var(--ink);border:1px solid var(--line);background:var(--surface)}
.tabs a[aria-current=page]{background:var(--inv-bg);color:var(--inv-fg);border-color:var(--inv-bg)}
.bar{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;align-items:center}
.seg{display:flex;flex-wrap:wrap;gap:6px}
.seg button{border:1px solid var(--line);background:var(--surface);border-radius:999px;padding:6px 12px;font:inherit;font-size:.85rem;cursor:pointer;display:inline-flex;gap:6px;align-items:center}
.seg button.on{background:var(--inv-bg);color:var(--inv-fg);border-color:var(--inv-bg)}
.seg b{font-variant-numeric:tabular-nums}
.dot{width:10px;height:10px;border-radius:50%;display:inline-block;flex:none}
.dot.r{background:var(--red)} .dot.y{background:var(--yel)} .dot.g{background:var(--grn)}
.bar select,.bar input{font:inherit;font-size:.85rem;padding:6px 10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink);min-width:0}
.goto{display:flex;flex-wrap:wrap;gap:8px}
.nav{display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin-left:auto}
.nav button{font:inherit;font-size:.85rem;min-width:36px;padding:6px 10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);cursor:pointer}
.tdia{margin:0;padding-top:10px;padding-left:max(16px,env(safe-area-inset-left,0px));padding-right:max(16px,env(safe-area-inset-right,0px));font-weight:600}
.tdia::first-letter{text-transform:uppercase}

/* Vista Día: plantas */
main{padding-block:12px 40px;padding-left:max(16px,env(safe-area-inset-left,0px));padding-right:max(16px,env(safe-area-inset-right,0px));display:flex;flex-direction:column;gap:10px}
.floor{display:grid;grid-template-columns:78px minmax(0,1fr);gap:10px;background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:10px}
.floor-h{display:flex;flex-direction:column;gap:4px}
.floor-h strong{font-size:.95rem}
.floor-h small{color:var(--mut);font-size:.72rem;line-height:1.5;display:flex;flex-wrap:wrap;gap:2px 8px}
.floor-h small span{display:inline-flex;align-items:center;gap:3px;font-variant-numeric:tabular-nums}
.rooms{display:grid;grid-template-columns:repeat(var(--cols),minmax(96px,1fr));gap:8px;overflow-x:auto;padding-bottom:2px}

/* Recuadro de habitación (vista Día) */
.card{display:flex;flex-direction:column;gap:5px;min-height:104px;border-radius:10px;padding:7px 6px 5px;cursor:pointer;transition:transform .08s}
.card:active{transform:scale(.98)}
.card[data-estado=bloqueada]{background:var(--red);color:var(--on-red)}
.card[data-estado=urgente]{background:var(--yel);color:var(--on-yel)}
.card[data-estado=libre]{background:var(--grn);color:var(--on-grn)}
.card-top{display:flex;justify-content:space-between;align-items:center;gap:4px}
.num{font:inherit;font-weight:700;font-size:1rem;background:none;border:0;color:inherit;padding:0;cursor:pointer;text-decoration:underline dotted;text-underline-offset:3px;font-variant-numeric:tabular-nums}
.warn{background:var(--surface);color:var(--warn);border-radius:6px;font-size:.7rem;padding:0 4px;font-weight:700}
.chips{display:flex;flex-wrap:wrap;align-content:flex-start;gap:3px;flex:1}
.chip{font-size:.66rem;line-height:1;padding:3px 5px;border-radius:5px;background:var(--chip);font-weight:600}
.card[data-estado=bloqueada] .chip,.c[data-e=bloqueada] .chip{background:var(--chip-red)}
.flags{display:grid;grid-template-columns:repeat(3,1fr);gap:2px;font-size:.78rem;font-weight:800;cursor:default;border-top:1px solid var(--chip);padding-top:4px}
.flags label{display:flex;align-items:center;justify-content:center;gap:2px;padding:2px 0;cursor:pointer}
.flags input{width:15px;height:15px;margin:0;accent-color:var(--inv-bg);flex:none}

/* Vista Calendario */
#vCal{padding-block:12px 16px;padding-left:max(16px,env(safe-area-inset-left,0px));padding-right:max(16px,env(safe-area-inset-right,0px))}
.cal{--roomw:68px;--rowh:120px;--colw:max(84px,calc((100cqw - var(--roomw)) / 15));container-type:inline-size;overflow:auto;background:var(--surface);border:1px solid var(--line);border-radius:12px;position:relative;overscroll-behavior:contain}
.cal-in{width:max-content;min-width:100%}
.cr{display:flex;width:100%}
.cr>.lab{position:sticky;left:0;z-index:2;flex:none;width:var(--roomw);display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.85rem;background:var(--surface);border-right:1px solid var(--line);border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums}
.cr.hd{position:sticky;top:0;z-index:4;background:var(--surface)}
.cr.hd>.lab{z-index:5;font-size:.7rem;color:var(--mut);font-weight:600;border-bottom:2px solid var(--line)}
.dh{flex:none;width:var(--colw);display:flex;flex-direction:column;align-items:center;justify-content:center;padding:4px 0;border-bottom:2px solid var(--line);font-size:.72rem;color:var(--mut);line-height:1.25;text-transform:capitalize}
.dh b{font-size:.85rem;color:var(--ink);font-variant-numeric:tabular-nums}
.dh.fs{background:var(--soft)}
.dh.hoy{background:var(--inv-bg);color:var(--inv-fg)}
.dh.hoy b{color:var(--inv-fg)}
.cr[data-n]{height:var(--rowh)}
.cr.fl{background:var(--soft);height:28px}
.cr.fl>.lab{background:var(--soft);font-size:.7rem;color:var(--mut);font-weight:700;letter-spacing:.03em;text-transform:uppercase}
.cr.fl .fill{flex:1;border-bottom:1px solid var(--line)}
.c{flex:none;width:calc(var(--colw) - 6px);margin:3px;height:calc(var(--rowh) - 6px);display:flex;flex-direction:column;gap:4px;border-radius:10px;padding:6px 5px 4px;cursor:pointer}
.c .num{font-size:.95rem}
.c .chips{overflow:hidden;min-height:0}
.c .chip{font-size:.58rem;padding:2px 4px}
.c .flags{font-size:.72rem;gap:1px}
.c .flags label{gap:1px}
.c .flags input{width:13px;height:13px}
.c[data-e=bloqueada]{background:var(--red);color:var(--on-red)}
.c[data-e=urgente]{background:var(--yel);color:var(--on-yel)}
.c[data-e=libre]{background:var(--grn);color:var(--on-grn)}

/* Ventana emergente */
dialog{border:0;border-radius:14px;padding:0;width:min(580px,calc(100vw - 20px));max-height:calc(100dvh - 20px);box-shadow:0 20px 60px rgba(0,0,0,.35);background:var(--surface);color:var(--ink);overflow:hidden}
dialog[open]{display:flex}
dialog::backdrop{background:var(--scrim)}
.dlg-in{display:flex;flex-direction:column;width:100%;max-height:calc(100dvh - 20px)}
.dlg-head{padding:12px 16px;display:flex;justify-content:space-between;align-items:flex-start;border-bottom:1px solid var(--line);border-top:8px solid var(--grn)}
dialog[data-estado=bloqueada] .dlg-head{border-top-color:var(--red)}
dialog[data-estado=urgente] .dlg-head{border-top-color:var(--yel)}
.dlg-head h2{margin:0;font-size:1.15rem}
.dlg-head small{display:block;color:var(--mut)}
.x{border:0;background:var(--soft);border-radius:8px;width:36px;height:36px;font-size:1rem;cursor:pointer}
.tasks{list-style:none;margin:0;padding:0;overflow:auto;flex:1;min-height:0}
.tasks li{display:grid;grid-template-columns:1fr auto;gap:2px 10px;padding:10px 16px;border-bottom:1px solid var(--line);align-items:center}
.tasks li.pend{background:var(--pend)}
.t-name{font-weight:600;display:flex;gap:8px;align-items:center;min-width:0}
.ico{width:28px;height:28px;border-radius:50%;background:var(--need);display:grid;place-items:center;font-size:.85rem;flex:none}
.fecha{grid-column:1;font-size:.8rem;color:var(--mut);padding-left:36px;display:flex;flex-wrap:wrap;align-items:center;gap:4px 8px}
.fecha label{display:inline-flex;align-items:center;gap:6px}
.fecha input{font:inherit;font-size:.82rem;padding:4px 6px;border:1px solid var(--line);border-radius:6px;background:var(--surface);color:var(--ink);min-width:0}
.acts{grid-column:2;grid-row:1 / span 2;display:flex;gap:10px;align-items:center}
.need{display:flex;align-items:center;gap:6px;font-size:.85rem;cursor:pointer;padding:6px 4px}
.need input{width:20px;height:20px;margin:0;accent-color:var(--need)}
.btn-done{background:var(--done);color:#fff;border:0;border-radius:8px;padding:9px 12px;font:inherit;font-size:.85rem;cursor:pointer;white-space:nowrap}
.xmlv{border-top:1px solid var(--line);padding:8px 16px;font-size:.8rem;color:var(--mut)}
.xmlv summary{cursor:pointer}
.xmlv pre{margin:8px 0 0;padding:10px;background:var(--soft);color:var(--ink);border-radius:8px;font:.72rem/1.5 var(--mono);overflow-x:auto;max-height:180px}
.dlg-foot{padding:10px 16px;border-top:1px solid var(--line);display:flex;justify-content:flex-end}
.btn{border:1px solid var(--line);background:var(--surface);border-radius:8px;padding:9px 16px;font:inherit;cursor:pointer}

#toast{position:fixed;left:50%;bottom:calc(18px + env(safe-area-inset-bottom,0px));transform:translateX(-50%);background:var(--toast);color:#fff;padding:10px 16px;border-radius:10px;font-size:.85rem;z-index:50;max-width:90vw}
.flash{outline:3px solid var(--inv-bg);outline-offset:2px}
.cr.flash{outline-offset:-3px}
.floor{scroll-margin-top:calc(var(--top-h,150px) + 10px)}
.error-msg{background:var(--surface);border:1px solid var(--red);color:var(--red);padding:14px;border-radius:10px}

/* Móvil */
@media (max-width:720px){
  main{padding-block:10px 40px}
  .floor{grid-template-columns:1fr;gap:6px;padding:8px}
  .floor-h{flex-direction:row;align-items:baseline;justify-content:space-between}
  .rooms{grid-template-columns:repeat(auto-fill,minmax(104px,1fr));overflow:visible}
  .goto{width:100%}
  .goto input,.goto select{flex:1 1 130px}
  .cal{--colw:max(96px,calc((100cqw - var(--roomw)) / 15))}
  .bar select{flex:1 1 160px}
  .nav{margin-left:0}
  .flags input{width:18px;height:18px}
  .c .flags input{width:15px;height:15px}
  dialog{width:calc(100vw - 12px);max-height:calc(100dvh - 12px)}
  .tasks li{grid-template-columns:1fr}
  .acts{grid-column:1;grid-row:auto;justify-content:space-between;padding-left:36px}
}
@media (prefers-reduced-motion: reduce){ .card{transition:none} }
</style>
</head>
<body>

<header class="top">
  <div class="top-row">
    <h1>Bloqueos de mantenimiento</h1>
    <nav class="tabs" aria-label="Vistas">
      <a data-vista="dia">Día</a>
      <a data-vista="calendario">Calendario</a>
    </nav>
    <span id="guardado" class="save" role="status"></span>
  </div>
  <div class="bar">
    <div class="seg" id="seg">
      <button type="button" data-estado="todas" class="on">Todas <b id="n-todas">0</b></button>
      <button type="button" data-estado="bloqueada"><i class="dot r"></i>Bloqueadas <b id="n-bloqueada">0</b></button>
      <button type="button" data-estado="urgente"><i class="dot y"></i>Urgentes <b id="n-urgente">0</b></button>
      <button type="button" data-estado="libre"><i class="dot g"></i>Libres <b id="n-libre">0</b></button>
    </div>
    <select id="fTarea" aria-label="Filtrar por tarea pendiente"></select>
    <div class="goto" role="group" aria-label="Ir a una planta">
      <select id="irPlanta" aria-label="Ir al inicio de una planta"></select>
    </div>
    <div class="nav" role="group" aria-label="Navegar por fechas">
      <button type="button" id="bMM" data-paso="-7">«</button>
      <button type="button" id="bM" data-paso="-1" title="Un día antes">‹</button>
      <button type="button" id="bHoy">Hoy</button>
      <button type="button" id="bP" data-paso="1" title="Un día después">›</button>
      <button type="button" id="bPP" data-paso="7">»</button>
      <input id="fFecha" type="date" min="2000-01-01" max="2100-12-31" aria-label="Ir a la fecha">
    </div>
  </div>
</header>

<div id="vDia">
  <p id="tituloDia" class="tdia"></p>
  <main id="plantas"><p>Cargando…</p></main>
</div>
<div id="vCal" hidden>
  <div id="cal" class="cal" aria-label="Calendario de habitaciones por día"></div>
</div>

<dialog id="dlg"></dialog>
<div id="toast" hidden></div>

<script>
'use strict';

/* ------------------------------ Configuración ------------------------------ */
const TAREAS = <?= json_encode(TAREAS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const MODO_HASH = false;          // false: ?vista=calendario · true: #calendario (versión de prueba)
const REFRESCO_MS = 20000;        // recarga automática (varios usuarios a la vez)
const COLUMNAS_VISIBLES = 15;     // días que caben en pantalla en el calendario
const LOTE_DIAS = 15;             // días que se añaden al llegar al borde del calendario

/* -------------------------------- Utilidades ------------------------------- */
const $   = id => document.getElementById(id);
const main = $('plantas');
const dlg  = $('dlg');
const calEl = $('cal');
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const pad = n => String(n).padStart(2, '0');

const NOMBRE_ESTADO = { bloqueada: 'Bloqueada', urgente: 'Urge', libre: 'Libre' };
const DIAS_CORTO = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];

function isoDe(d) { return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; }
function deIso(iso) { const [y, m, d] = iso.split('-').map(Number); return new Date(y, m - 1, d); }
function hoy() { return isoDe(new Date()); }
function sumaDias(iso, n) { const d = deIso(iso); d.setDate(d.getDate() + n); return isoDe(d); }
function difDias(a, b) {   // a - b en días
  const [y1, m1, d1] = a.split('-').map(Number), [y2, m2, d2] = b.split('-').map(Number);
  return Math.round((Date.UTC(y1, m1 - 1, d1) - Date.UTC(y2, m2 - 1, d2)) / 86400000);
}
function fmt(iso) { const [y, m, d] = iso.split('-'); return `${d}/${m}/${y}`; }
function etiquetaDia(iso) { return `${DIAS_CORTO[deIso(iso).getDay()]} ${fmt(iso)}`; }
function relTxt(iso, ref) {      // cuánto tiempo pasó entre la fecha de la tarea y el día de la vista
  if (!iso) return 'Sin registro de realización';
  const n = difDias(ref, iso);
  if (ref === HOY) return n <= 0 ? 'hoy' : n === 1 ? 'ayer' : `hace ${n} días`;
  return n <= 0 ? 'ese mismo día' : n === 1 ? '1 día antes' : `${n} días antes`;
}
const HOY = hoy();

/* ------------------------------- Transporte -------------------------------- */
/* >>> TRANSPORTE (la versión de prueba lo sustituye por un servidor simulado en el navegador) */
async function apiCargar() {
  const res = await fetch('?accion=datos', { cache: 'no-store' });
  if (!res.ok) {
    let msg = 'HTTP ' + res.status;
    try { msg = (await res.json()).error || msg; } catch (e) {}
    throw new Error(msg);
  }
  return res.text();
}
async function apiGuardar(cuerpo) {
  const res = await fetch('?accion=guardar', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: cuerpo });
  const j = await res.json().catch(() => ({}));
  if (!res.ok || !j.ok) throw new Error(j.error || 'HTTP ' + res.status);
}
/* <<< TRANSPORTE */

/* ---------------------------------- Modelo --------------------------------- */
// hab: numero -> { numero, planta, snaps: [ {fecha, estado, tareas:{id:{pendiente, ultima}}} ] }  (snaps ordenados por fecha)
// Un día sin registro propio hereda el último registro anterior; antes del primero, la habitación está libre y sin tareas.
let hab = new Map();
let listaHab = [];

const vacias = () => { const t = {}; TAREAS.forEach(x => t[x.id] = { pendiente: false, ultima: '' }); return t; };
const estadoDe = r => r.bloqueada ? 'bloqueada' : r.urgente ? 'urgente' : 'libre';
const hayPend = r => TAREAS.some(t => r.tareas[t.id].pendiente);

function parsear(texto) {
  const doc = new DOMParser().parseFromString(texto, 'application/xml');
  if (doc.querySelector('parsererror')) throw new Error('XML no válido');
  const mapa = new Map();
  doc.querySelectorAll('habitacion').forEach(h => {
    const o = { numero: h.getAttribute('numero'), planta: Number(h.getAttribute('planta')), snaps: [] };
    h.querySelectorAll(':scope > dia').forEach(d => {
      const tareas = vacias();
      d.querySelectorAll('tarea').forEach(x => {
        const id = x.getAttribute('id');
        if (tareas[id]) tareas[id] = { pendiente: x.getAttribute('pendiente') === '1', ultima: x.getAttribute('ultima') || '' };
      });
      const e = d.getAttribute('estado');
      o.snaps.push({ fecha: d.getAttribute('fecha'), estado: NOMBRE_ESTADO[e] ? e : 'libre', tareas });
    });
    o.snaps.sort((a, b) => a.fecha < b.fecha ? -1 : a.fecha > b.fecha ? 1 : 0);
    mapa.set(o.numero, o);
  });
  return mapa;
}
function ordenarHab() {
  listaHab = [...hab.values()].sort((a, b) => a.planta - b.planta || Number(a.numero) - Number(b.numero));
}

// Estado efectivo de una habitación en una fecha (copia que se puede modificar y guardar con commit)
function getRoom(num, fecha) {
  const h = hab.get(num);
  const r = { numero: num, planta: h.planta, fecha, bloqueada: false, urgente: false, tareas: vacias(), propio: false };
  let s = null;
  for (const x of h.snaps) { if (x.fecha <= fecha) s = x; else break; }
  if (s) {
    r.bloqueada = s.estado === 'bloqueada';
    r.urgente = s.estado === 'urgente';
    TAREAS.forEach(t => { r.tareas[t.id] = { pendiente: s.tareas[t.id].pendiente, ultima: s.tareas[t.id].ultima }; });
    r.propio = s.fecha === fecha;
  }
  return r;
}
function guardarSnap(r) {
  const h = hab.get(r.numero);
  const tareas = {};
  TAREAS.forEach(t => { tareas[t.id] = { pendiente: r.tareas[t.id].pendiente, ultima: r.tareas[t.id].ultima }; });
  const snap = { fecha: r.fecha, estado: estadoDe(r), tareas };
  const i = h.snaps.findIndex(s => s.fecha >= r.fecha);
  if (i === -1) h.snaps.push(snap);
  else if (h.snaps[i].fecha === r.fecha) h.snaps[i] = snap;
  else h.snaps.splice(i, 0, snap);
}

/* ----------------------------------- Guardado ------------------------------------ */
let cadena = Promise.resolve();
let enCurso = 0;
let huboError = false;

function mostrarGuardado(txt, err) {
  const s = $('guardado');
  s.textContent = txt;
  s.classList.toggle('err', !!err);
}
function toast(msg) {
  const t = $('toast');
  t.textContent = msg; t.hidden = false;
  clearTimeout(toast.t);
  toast.t = setTimeout(() => t.hidden = true, 5000);
}
function enviar(r) {
  const cuerpo = JSON.stringify({ numero: r.numero, fecha: r.fecha, estado: estadoDe(r), tareas: r.tareas });
  enCurso++; huboError = false;
  mostrarGuardado('Guardando…');
  // Se encadenan para que lleguen al servidor en el mismo orden en que se hicieron
  cadena = cadena.then(async () => {
    try {
      await apiGuardar(cuerpo);
    } catch (e) {
      huboError = true;
      toast('No se pudo guardar la habitación ' + r.numero + ' (' + fmt(r.fecha) + '): ' + e.message);
    } finally {
      enCurso--;
      if (!enCurso) mostrarGuardado(huboError ? 'Error al guardar' : 'Guardado ✓', huboError);
    }
  });
}

/* ------------------------- Cambios sobre una habitación -------------------------- */
// r es el estado de una habitación en un día; al guardarse se crea (o actualiza) el registro de ese día
function commit(r) {
  guardarSnap(r);
  refrescarVistas(r.numero);
  if (modalNum === r.numero) updateModal();
  enviar(r);
}

// El estado solo se cambia desde las casillas B / U / L del recuadro.
// Asignar o completar tareas NO modifica el estado, salvo al completar la última pendiente (pasa a libre).
function setEstado(r, nuevo) {
  if (estadoDe(r) === nuevo) { refrescarVistas(r.numero); return; }   // siempre hay un estado marcado
  r.bloqueada = nuevo === 'bloqueada';
  r.urgente = nuevo === 'urgente';
  commit(r);
}
function setPendiente(r, id, val) {
  r.tareas[id].pendiente = val;
  commit(r);
}
function marcarRealizada(r, id) {
  const teniaPendientes = hayPend(r);
  r.tareas[id].pendiente = false;
  r.tareas[id].ultima = r.fecha;                 // la fecha del día que se está viendo
  if (teniaPendientes && !hayPend(r)) { r.bloqueada = false; r.urgente = false; }
  commit(r);
}
function setFecha(r, id, valor) {
  if (valor !== '' && (!/^\d{4}-\d{2}-\d{2}$/.test(valor) || valor > r.fecha || valor < '2000-01-01')) {
    updateModal();
    toast('La fecha debe estar entre el 01/01/2000 y el día de esta vista (' + fmt(r.fecha) + ').');
    return;
  }
  r.tareas[id].ultima = valor;
  commit(r);
}

function refrescarVistas(num) {
  if (vista === 'dia') { updateCard(num); updateFloors(); updateStats(); }
  else refrescarFila(num);
}

/* =============================== VISTA DÍA =============================== */
const cards = new Map();    // numero -> elemento DOM
const filtro = { estado: 'todas', tarea: '' };
let diaActual = HOY;

function buildFloors() {
  main.innerHTML = '';
  cards.clear();
  const porPlanta = new Map();
  listaHab.forEach(o => {
    if (!porPlanta.has(o.planta)) porPlanta.set(o.planta, []);
    porPlanta.get(o.planta).push(o);
  });
  porPlanta.forEach((lista, p) => {
    const sec = document.createElement('section');
    sec.className = 'floor';
    sec.dataset.planta = p;
    sec.innerHTML = `<div class="floor-h"><strong>Planta ${p}</strong><small class="fcount"></small></div>
                     <div class="rooms" style="--cols:${lista.length}"></div>`;
    const grid = sec.querySelector('.rooms');
    lista.forEach(o => { const c = crearCard(o.numero); cards.set(o.numero, c); grid.appendChild(c); });
    main.appendChild(sec);
  });
}

function crearCard(num) {
  const c = document.createElement('div');
  c.className = 'card';
  c.dataset.num = num;
  c.innerHTML = `
    <div class="card-top">
      <button type="button" class="num" aria-label="Abrir tareas de la habitación ${esc(num)}">${esc(num)}</button>
      <span class="warn" hidden title="Tiene tareas pendientes y no está bloqueada">⚠ bloquear</span>
    </div>
    <div class="chips"></div>
    <div class="flags" role="group" aria-label="Estado de la habitación ${esc(num)}">
      <label title="Bloqueada"><input type="checkbox" data-set="bloqueada" aria-label="Bloqueada"> B</label>
      <label title="Urge"><input type="checkbox" data-set="urgente" aria-label="Urge"> U</label>
      <label title="Libre"><input type="checkbox" data-set="libre" aria-label="Libre"> L</label>
    </div>`;
  return c;
}

function updateCard(num) {
  const c = cards.get(num);
  if (!c) return;
  const r = getRoom(num, diaActual);
  const est = estadoDe(r);
  c.dataset.estado = est;
  c.querySelectorAll('[data-set]').forEach(i => { i.checked = i.dataset.set === est; });
  const pend = TAREAS.filter(t => r.tareas[t.id].pendiente);
  c.querySelector('.chips').innerHTML = pend.map(t => `<span class="chip">${esc(t.corto)}</span>`).join('');
  c.querySelector('.warn').hidden = !(pend.length && est !== 'bloqueada');
  c.hidden = !cumple(r);
}

function updateFloors() {
  const cuenta = {};
  listaHab.forEach(o => {
    const e = estadoDe(getRoom(o.numero, diaActual));
    const f = cuenta[o.planta] || (cuenta[o.planta] = { bloqueada: 0, urgente: 0 });
    if (e === 'bloqueada') f.bloqueada++; else if (e === 'urgente') f.urgente++;
  });
  main.querySelectorAll('.floor').forEach(sec => {
    const f = cuenta[sec.dataset.planta] || { bloqueada: 0, urgente: 0 };
    sec.querySelector('.fcount').innerHTML =
      `<span><i class="dot r"></i>${f.bloqueada}</span><span><i class="dot y"></i>${f.urgente}</span>`;
    sec.hidden = ![...sec.querySelectorAll('.card')].some(c => !c.hidden);
  });
}

function updateStats() {
  const n = { todas: listaHab.length, bloqueada: 0, urgente: 0, libre: 0 };
  listaHab.forEach(o => n[estadoDe(getRoom(o.numero, diaActual))]++);
  Object.keys(n).forEach(k => $('n-' + k).textContent = n[k]);
}

function updateAll() {
  listaHab.forEach(o => updateCard(o.numero));
  updateFloors();
  updateStats();
}

function cumple(r) {
  if (filtro.estado !== 'todas' && estadoDe(r) !== filtro.estado) return false;
  if (filtro.tarea && !r.tareas[filtro.tarea].pendiente) return false;
  return true;
}

function renderDia() {
  $('tituloDia').textContent = deIso(diaActual).toLocaleDateString('es-ES', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
    + (diaActual === HOY ? ' · hoy' : '');
  $('fFecha').value = diaActual;
  updateAll();
}

main.addEventListener('change', e => {
  const cb = e.target.closest('input[data-set]');
  if (!cb) return;
  setEstado(getRoom(cb.closest('.card').dataset.num, diaActual), cb.dataset.set);
});
main.addEventListener('click', e => {
  const card = e.target.closest('.card');
  if (!card || e.target.closest('.flags')) return;
  openModal(card.dataset.num, diaActual);
});

/* ============================== VISTA CALENDARIO ============================== */
// Filas = habitaciones, columnas = días. Se muestran 15 días a partir de hoy y se pueden recorrer
// hacia delante y hacia atrás sin límite: al acercarse al borde se añaden más días.
const cal = { dias: [], ini: null, fin: null, colw: 84, rowh: 120, raf: 0, filas: [], tops: [] };
const DIAS_ANTES = 6, DIAS_DESPUES = 6;     // días de reserva a cada lado de los 15 visibles
const FILAS_CERCA = 6, FILAS_LEJOS = 14;    // filas que se dibujan / se retiran alrededor de lo visible
const MAX_ETIQUETAS = 3;                    // etiquetas por recuadro: si hay más, se muestran 2 y "+N" (caben 3 líneas)

function rangoDias(desde, n) { const a = []; for (let i = 0; i < n; i++) a.push(sumaDias(desde, i)); return a; }

function cabHtml(f) {
  const d = deIso(f), dow = d.getDay();
  return `<div class="dh${f === HOY ? ' hoy' : ''}${dow === 0 || dow === 6 ? ' fs' : ''}" data-d="${f}"><span>${DIAS_CORTO[dow]}</span><b>${pad(d.getDate())}/${pad(d.getMonth() + 1)}</b></div>`;
}

function chipsHtml(pend) {
  const ver = pend.length > MAX_ETIQUETAS ? pend.slice(0, MAX_ETIQUETAS - 1) : pend;
  return ver.map(t => `<span class="chip">${esc(t.corto)}</span>`).join('') +
    (pend.length > MAX_ETIQUETAS ? `<span class="chip">+${pend.length - ver.length}</span>` : '');
}

function celdaHtml(num, f) {
  const r = getRoom(num, f), e = estadoDe(r);
  const pend = TAREAS.filter(t => r.tareas[t.id].pendiente);
  const ck = k => e === k ? ' checked' : '';
  return `<div class="c" data-d="${f}" data-e="${e}" data-p="${pend.map(t => t.id).join(',')}">` +
    `<div class="card-top"><span class="num">${num}</span><span class="warn" title="Tiene tareas pendientes y no está bloqueada"${pend.length && e !== 'bloqueada' ? '' : ' hidden'}>⚠</span></div>` +
    `<div class="chips" title="${esc(pend.map(t => t.nombre).join(', '))}">${chipsHtml(pend)}</div>` +
    `<div class="flags"><label title="Bloqueada"><input type="checkbox" data-set="bloqueada"${ck('bloqueada')} aria-label="Bloqueada"> B</label>` +
    `<label title="Urge"><input type="checkbox" data-set="urgente"${ck('urgente')} aria-label="Urge"> U</label>` +
    `<label title="Libre"><input type="checkbox" data-set="libre"${ck('libre')} aria-label="Libre"> L</label></div></div>`;
}

// Las 256 filas existen siempre (vacías, de alto fijo); solo se rellenan con recuadros las que están
// cerca de lo que se ve, y se vacían las que quedan lejos. Así la carga no depende del número de habitaciones.
function buildCal(centro) {
  cal.dias = rangoDias(sumaDias(centro, -DIAS_ANTES), DIAS_ANTES + COLUMNAS_VISIBLES + DIAS_DESPUES);
  cal.ini = cal.dias[0];
  cal.fin = cal.dias[cal.dias.length - 1];
  let h = `<div class="cal-in"><div class="cr hd"><div class="lab">Hab.</div>${cal.dias.map(cabHtml).join('')}</div>`;
  let plantaAnt = null;
  listaHab.forEach(o => {
    if (o.planta !== plantaAnt) {
      plantaAnt = o.planta;
      h += `<div class="cr fl" data-planta="${o.planta}"><div class="lab">Planta ${o.planta}</div><div class="fill"></div></div>`;
    }
    h += `<div class="cr" data-n="${o.numero}"><div class="lab">${o.numero}</div></div>`;
  });
  calEl.innerHTML = h + '</div>';
  cal.filas = [...calEl.querySelectorAll('.cr[data-n]')];
  ajustarCal();
  calEl.scrollTop = 0;
  calEl.scrollLeft = DIAS_ANTES * cal.colw;     // el día pedido queda en la primera columna
  poblarFilas();
  actualizarFechaCal();
}

function ajustarCal() {
  const top = calEl.getBoundingClientRect().top;
  calEl.style.height = Math.max(360, window.innerHeight - top - 16) + 'px';
  const dh = calEl.querySelector('.dh');
  if (dh) cal.colw = dh.getBoundingClientRect().width || cal.colw;
  if (cal.filas.length) {
    cal.rowh = cal.filas[0].offsetHeight || cal.rowh;
    cal.tops = cal.filas.map(r => r.offsetTop);
  }
}

function llenarFila(row) {
  const num = row.dataset.n;
  row.insertAdjacentHTML('beforeend', cal.dias.map(f => celdaHtml(num, f)).join(''));
  row.dataset.ok = '1';
}
function vaciarFila(row) {
  while (row.children.length > 1) row.lastElementChild.remove();
  delete row.dataset.ok;
}
function poblarFilas() {
  const st = calEl.scrollTop, h = calEl.clientHeight, rh = cal.rowh;
  const cercaD = st - FILAS_CERCA * rh, cercaH = st + h + FILAS_CERCA * rh;
  const lejosD = st - FILAS_LEJOS * rh, lejosH = st + h + FILAS_LEJOS * rh;
  cal.filas.forEach((row, i) => {
    const t = cal.tops[i], b = t + rh;
    if (!row.dataset.ok) { if (b >= cercaD && t <= cercaH) llenarFila(row); }
    else if (b < lejosD || t > lejosH) vaciarFila(row);
  });
}

function agregarDer(n) {
  const nuevos = rangoDias(sumaDias(cal.fin, 1), n);
  cal.dias.push(...nuevos);
  cal.fin = cal.dias[cal.dias.length - 1];
  calEl.querySelector('.hd').insertAdjacentHTML('beforeend', nuevos.map(cabHtml).join(''));
  calEl.querySelectorAll('.cr[data-ok]').forEach(row => row.insertAdjacentHTML('beforeend', nuevos.map(f => celdaHtml(row.dataset.n, f)).join('')));
}
function agregarIzq(n) {
  const nuevos = rangoDias(sumaDias(cal.ini, -n), n);
  cal.dias.unshift(...nuevos);
  cal.ini = cal.dias[0];
  calEl.querySelector('.hd > .lab').insertAdjacentHTML('afterend', nuevos.map(cabHtml).join(''));
  calEl.querySelectorAll('.cr[data-ok]').forEach(row => row.querySelector('.lab').insertAdjacentHTML('afterend', nuevos.map(f => celdaHtml(row.dataset.n, f)).join('')));
  calEl.scrollLeft += n * cal.colw;        // mantiene en pantalla lo que se estaba viendo
}

function extenderCal() {
  const sl = calEl.scrollLeft, w = calEl.clientWidth, sw = calEl.scrollWidth, cw = cal.colw;
  if (sw - (sl + w) < 4 * cw) agregarDer(LOTE_DIAS);
  if (sl < 4 * cw) agregarIzq(LOTE_DIAS);
  actualizarFechaCal();
}
function actualizarFechaCal() {
  if (vista !== 'calendario') return;
  $('fFecha').value = sumaDias(cal.ini, Math.round(calEl.scrollLeft / cal.colw));
}
calEl.addEventListener('scroll', () => {
  if (cal.raf) return;
  cal.raf = requestAnimationFrame(() => { cal.raf = 0; extenderCal(); poblarFilas(); });
});

function actualizarCelda(c, num) {
  const r = getRoom(num, c.dataset.d), e = estadoDe(r);
  const pend = TAREAS.filter(t => r.tareas[t.id].pendiente);
  c.dataset.e = e;
  c.querySelector('.warn').hidden = !(pend.length && e !== 'bloqueada');
  c.querySelectorAll('[data-set]').forEach(i => { i.checked = i.dataset.set === e; });
  const sig = pend.map(t => t.id).join(',');
  if (c.dataset.p !== sig) {
    c.dataset.p = sig;
    const ch = c.querySelector('.chips');
    ch.innerHTML = chipsHtml(pend);
    ch.title = pend.map(t => t.nombre).join(', ');
  }
}
function refrescarFila(num) {
  const row = calEl.querySelector(`.cr[data-n="${num}"]`);
  if (row && row.dataset.ok) row.querySelectorAll('.c').forEach(c => actualizarCelda(c, num));
}
function refrescarTodoCal() {
  calEl.querySelectorAll('.cr[data-ok]').forEach(row => refrescarFila(row.dataset.n));
}
function calIr(fecha) { buildCal(fecha); }

calEl.addEventListener('change', e => {
  const cb = e.target.closest('input[data-set]');
  if (!cb) return;
  const c = cb.closest('.c');
  setEstado(getRoom(c.parentElement.dataset.n, c.dataset.d), cb.dataset.set);
});
calEl.addEventListener('click', e => {
  const c = e.target.closest('.c');
  if (!c || e.target.closest('.flags')) return;
  openModal(c.parentElement.dataset.n, c.dataset.d);
});

/* ------------------------------ Ventana emergente ------------------------------- */
let modalNum = null, modalFecha = null;

function openModal(num, fecha) {
  const r = getRoom(num, fecha);
  modalNum = num; modalFecha = fecha;
  dlg.innerHTML = `
    <div class="dlg-in">
      <div class="dlg-head">
        <div>
          <h2>Habitación ${esc(num)}</h2>
          <small>Planta ${r.planta} · ${esc(etiquetaDia(fecha))}</small>
          <small id="dlgEstado"></small>
        </div>
        <button type="button" class="x" data-close aria-label="Cerrar">✕</button>
      </div>
      <ul class="tasks">
        ${TAREAS.map(t => `
          <li data-id="${esc(t.id)}">
            <div class="t-name"><span class="ico">${t.icono}</span>${esc(t.nombre)}</div>
            <div class="fecha"><label>Última vez <input type="date" data-fecha min="2000-01-01" aria-label="Fecha de la última realización de ${esc(t.nombre)}"></label><span class="rel"></span></div>
            <div class="acts">
              <label class="need"><input type="checkbox" data-need> Necesita</label>
              <button type="button" class="btn-done" data-done>Realizada</button>
            </div>
          </li>`).join('')}
      </ul>
      <details class="xmlv"><summary>Cómo queda en habitaciones.xml</summary><pre id="xmlHab"></pre></details>
      <div class="dlg-foot"><button type="button" class="btn" data-close>Cerrar</button></div>
    </div>`;
  updateModal();
  dlg.showModal();
}

function updateModal() {
  if (modalNum === null) return;
  const r = getRoom(modalNum, modalFecha);
  const e = estadoDe(r);
  dlg.dataset.estado = e;
  $('dlgEstado').textContent = 'Estado: ' + NOMBRE_ESTADO[e] + ' · ' +
    (r.propio ? 'registro propio de este día' : 'heredado del último registro anterior');
  const con = TAREAS.filter(t => r.tareas[t.id].pendiente || r.tareas[t.id].ultima);
  $('xmlHab').textContent =
    `<habitacion numero="${r.numero}">\n  <dia fecha="${r.fecha}" estado="${e}">\n` +
    con.map(t => `    <tarea id="${t.id}" pendiente="${r.tareas[t.id].pendiente ? 1 : 0}" ultima="${r.tareas[t.id].ultima}"/>`).join('\n') +
    `${con.length ? '\n' : ''}  </dia>\n</habitacion>` + (r.propio ? '' : '\n(se guardará al hacer un cambio)');
  dlg.querySelectorAll('li[data-id]').forEach(li => {
    const t = r.tareas[li.dataset.id];
    li.classList.toggle('pend', t.pendiente);
    li.querySelector('[data-need]').checked = t.pendiente;
    const inp = li.querySelector('[data-fecha]');
    inp.max = r.fecha;
    if (inp.value !== t.ultima) inp.value = t.ultima;
    li.querySelector('.rel').textContent = relTxt(t.ultima, r.fecha);
  });
}

dlg.addEventListener('click', e => {
  if (e.target === dlg || e.target.closest('[data-close]')) { dlg.close(); return; }   // clic fuera o botón cerrar
  const done = e.target.closest('[data-done]');
  if (done) marcarRealizada(getRoom(modalNum, modalFecha), done.closest('li').dataset.id);
});
dlg.addEventListener('change', e => {
  if (modalNum === null) return;
  const r = getRoom(modalNum, modalFecha);
  const id = e.target.closest('li') && e.target.closest('li').dataset.id;
  if (e.target.matches('[data-need]')) setPendiente(r, id, e.target.checked);
  else if (e.target.matches('[data-fecha]')) setFecha(r, id, e.target.value);
});
dlg.addEventListener('close', () => { modalNum = null; modalFecha = null; });

/* --------------------------- Vistas y controles de cabecera --------------------------- */
let vista = 'dia';

const vistaDeUrl = () => {
  const v = MODO_HASH ? location.hash.slice(1) : new URLSearchParams(location.search).get('vista');
  return v === 'calendario' ? 'calendario' : 'dia';
};
const urlDe = v => MODO_HASH ? '#' + v : '?vista=' + v;

function irVista(v) {
  vista = v;
  window.scrollTo(0, 0);      // al cambiar de vista se parte siempre desde arriba
  $('vDia').hidden = v !== 'dia';
  $('vCal').hidden = v !== 'calendario';
  $('seg').hidden = $('fTarea').hidden = v !== 'dia';
  document.querySelectorAll('.tabs a').forEach(a => {
    if (a.dataset.vista === v) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
  poblarIr();
  $('bMM').title = v === 'dia' ? 'Una semana antes' : '15 días antes';
  $('bPP').title = v === 'dia' ? 'Una semana después' : '15 días después';
  if (v === 'dia') { buildFloors(); renderDia(); }
  else buildCal(HOY);
  actualizarTopH();
}

document.querySelectorAll('.tabs a').forEach(a => {
  a.href = urlDe(a.dataset.vista);
  a.addEventListener('click', e => {
    e.preventDefault();
    if (vista === a.dataset.vista) return;
    try { history.pushState(null, '', urlDe(a.dataset.vista)); } catch (err) {}
    irVista(a.dataset.vista);
  });
});
window.addEventListener('popstate', () => { if (vistaDeUrl() !== vista) irVista(vistaDeUrl()); });
window.addEventListener('hashchange', () => { if (vistaDeUrl() !== vista) irVista(vistaDeUrl()); });
window.addEventListener('resize', () => { actualizarTopH(); if (vista === 'calendario') { ajustarCal(); poblarFilas(); } });

// «  ‹  Hoy  ›  »  y selector de fecha: en la vista Día cambian de día; en el calendario recorren las columnas
document.querySelectorAll('[data-paso]').forEach(b => b.addEventListener('click', () => {
  const p = Number(b.dataset.paso);
  if (vista === 'dia') { diaActual = sumaDias(diaActual, p); renderDia(); }
  else calEl.scrollBy({ left: (Math.abs(p) === 1 ? p : p > 0 ? COLUMNAS_VISIBLES : -COLUMNAS_VISIBLES) * cal.colw, behavior: 'smooth' });
}));
$('bHoy').addEventListener('click', () => {
  if (vista === 'dia') { diaActual = HOY; renderDia(); } else calIr(HOY);
});
$('fFecha').addEventListener('change', e => {
  const v = e.target.value;
  if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) return;
  if (vista === 'dia') { diaActual = v; renderDia(); } else calIr(v);
});

/* ------------------------------- Filtros (vista Día) ------------------------------ */
$('seg').addEventListener('click', e => {
  const b = e.target.closest('button[data-estado]');
  if (!b) return;
  filtro.estado = b.dataset.estado;
  document.querySelectorAll('#seg button').forEach(x => x.classList.toggle('on', x === b));
  updateAll();
});
const selTarea = $('fTarea');
selTarea.innerHTML = '<option value="">Tarea pendiente: todas</option>' +
  TAREAS.map(t => `<option value="${esc(t.id)}">${esc(t.nombre)}</option>`).join('');
selTarea.addEventListener('change', () => { filtro.tarea = selTarea.value; updateAll(); });

/* ------------------------------ Ir al inicio de una planta ------------------------------ */
function poblarIr() {
  const plantas = [...new Set(listaHab.map(o => o.planta))];
  $('irPlanta').innerHTML = '<option value="">Ir a planta…</option>' + plantas.map(p => {
    const hs = listaHab.filter(o => o.planta === p);
    return `<option value="${p}">Planta ${p} (${hs[0].numero}–${hs[hs.length - 1].numero})</option>`;
  }).join('');
}
function actualizarTopH() {
  document.documentElement.style.setProperty('--top-h', document.querySelector('.top').offsetHeight + 'px');
}
function destacar(el) {
  el.classList.add('flash');
  setTimeout(() => el.classList.remove('flash'), 2200);
}
// Desplaza la página para que el elemento quede justo bajo la cabecera fija (salto directo y fiable)
function posicionarBajoCabecera(el) {
  const hh = document.querySelector('.top').getBoundingClientRect().bottom + 10;
  window.scrollTo(0, Math.max(0, window.scrollY + el.getBoundingClientRect().top - hh));
  requestAnimationFrame(() => {
    if (Math.abs(el.getBoundingClientRect().top - hh) > 4) el.scrollIntoView({ block: 'start' });
  });
}
function irAPlanta(p) {
  if (!p) return;
  if (vista === 'dia') {
    const sec = main.querySelector(`.floor[data-planta="${p}"]`);
    if (!sec || sec.hidden) { toast('La planta ' + p + ' no tiene habitaciones con el filtro actual.'); return; }
    posicionarBajoCabecera(sec);
    destacar(sec);
  } else {
    const band = calEl.querySelector(`.cr.fl[data-planta="${p}"]`);
    if (!band) return;
    calEl.scrollTo({ top: Math.max(0, band.offsetTop - calEl.querySelector('.hd').offsetHeight), behavior: 'auto' });
    poblarFilas();
    destacar(band);
  }
}
const selPlanta = $('irPlanta');
selPlanta.addEventListener('change', e => irAPlanta(e.target.value));
// Al abrirlo vuelve a "Ir a planta…", así elegir otra vez la misma planta también funciona;
// con el teclado, las flechas recorren las plantas una a una desde donde estés.
['pointerdown', 'focus'].forEach(ev => selPlanta.addEventListener(ev, () => { selPlanta.value = ''; }));

/* ------------------------- Recarga periódica (multiusuario) ------------------------- */
async function refrescar() {
  if (enCurso || dlg.open || document.hidden) return;
  try {
    const nuevo = parsear(await apiCargar());
    if (enCurso || dlg.open) return;
    if (JSON.stringify([...nuevo]) === JSON.stringify([...hab])) return;
    const mismas = nuevo.size === hab.size && [...nuevo.keys()].every(k => hab.has(k));
    hab = nuevo; ordenarHab();
    if (!mismas) { irVista(vista); return; }
    if (vista === 'dia') updateAll(); else refrescarTodoCal();
  } catch (e) { /* se reintentará en el siguiente ciclo */ }
}

/* ----------------------------------- Inicio ----------------------------------- */
(async function init() {
  try {
    hab = parsear(await apiCargar());
    ordenarHab();
    irVista(vistaDeUrl());
    setInterval(refrescar, REFRESCO_MS);
  } catch (e) {
    main.innerHTML = `<div class="error-msg"><b>No se pudieron cargar los datos.</b><br>${esc(e.message)}</div>`;
  }
})();
</script>
</body>
</html>
