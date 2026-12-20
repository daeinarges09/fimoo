<?php
declare(strict_types=1);
/*
 * Filmju personal catalog client — version 3.0 — one PHP file, PHP 8+, curl + dom.
 * Localhost only. No shared/public deployment. Credentials are optional.
 * Fill BOTH constants, or set FILMJU_MOBILE / FILMJU_PASSWORD on the server.
 * A configured response is submitted through the normal login form.
 * If the provider rejects it, show a fresh challenge and require manual entry.
 */
const BASE = 'https://tdmmo.xyz/';
const MOBILE = '09356050824';
const PASSWORD = '123456';
// user-provided response; use '' to always show the challenge.
const CAPTCHA_RESPONSE = '100';
// Optional permanent PRIVATE directory outside the web document root.
const STATE_DIR = '';
const CATALOG_PATHS = ['/', '/index', '/index.php', '/movie', '/movie.php',
    '/list', '/list.php', '/search', '/search.php', '/filters', '/filters.php',
    '/s-earchcast', '/s-earchcast.php', '/faves', '/faves.php'];
const QUERY_POST_PATHS = ['/search','/search.php','/filters','/filters.php',
    '/list','/list.php','/s-earchcast','/s-earchcast.php'];
const AUTH_PATHS = ['/login','/login.php','/form-login','/captcha','/acts/api'];
const IMAGE_HOSTS = ['tdmmo.xyz','vd1.findmylinkes.ir','rubifa.ir'];

ini_set('display_errors','0');
ini_set('session.use_strict_mode','1');
umask(0077);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$scriptNonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$scriptNonce."'; connect-src 'self'; style-src 'unsafe-inline'; img-src data: https://tdmmo.xyz https://vd1.findmylinkes.ir http://vd1.findmylinkes.ir https://rubifa.ir; media-src https: http:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
    || !preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$/D', $host)) {
    http_response_code(403);
    exit('This personal client is available only from localhost.');
}
if (!extension_loaded('curl') || !class_exists('DOMDocument')) {
    http_response_code(500);
    exit('PHP extensions curl and dom are required.');
}
session_set_cookie_params(['lifetime'=>0,'httponly'=>true,'samesite'=>'Strict',
    'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$_SESSION['pending_key'] ??= bin2hex(random_bytes(24));

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
}
function scalar($v): string { return is_scalar($v) ? (string)$v : ''; }
function localUrl(string $route='/'): string { return '?r='.rawurlencode($route); }
function pathOf(string $route): string { return parse_url($route, PHP_URL_PATH) ?: '/'; }
function originParts(string $url): ?array {
    if ($url === '' || strlen($url)>8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return null;
    $p = parse_url($url);
    if ($p === false || isset($p['user']) || isset($p['pass'])) return null;
    return $p;
}
// Resolve same-origin catalog links; no arbitrary external redirects or proxy.
function remoteRoute(string $href, string $current='/', bool $auth=false): ?string {
    $href = trim($href);
    if ($href === '') return null;
    $p = originParts($href);
    if ($p === null) return null;
    if (isset($p['scheme']) && !in_array(strtolower($p['scheme']), ['http','https'], true)) return null;
    if (isset($p['host']) && strtolower($p['host']) !== 'tdmmo.xyz') return null;
    if (isset($p['scheme']) && !isset($p['host'])) return null;
    if (isset($p['port']) && !in_array((int)$p['port'], [80,443], true)) return null;
    $path = $p['path'] ?? '';
    if ($path === '') $path = isset($p['host']) ? '/' : pathOf($current);
    elseif ($path[0] !== '/') {
        while (str_starts_with($path,'./')) $path=substr($path,2);
        $path='/'.ltrim($path,'/');
    }
    if (!in_array($path, $auth ? array_merge(CATALOG_PATHS, AUTH_PATHS) : CATALOG_PATHS, true)) return null;
    $query = isset($p['query']) && $p['query'] !== '' ? '?'.preg_replace_callback(
        '/[^\x21-\x7e]/',static fn($m)=>rawurlencode($m[0]),$p['query']) : '';
    return $path.$query;
}
function privateDirectory(): string {
    // Stable per installation directory, independent of browser and PHP session ID.
    $dir = STATE_DIR !== '' ? STATE_DIR : sys_get_temp_dir().DIRECTORY_SEPARATOR
        .'filmju-personal-'.substr(hash('sha256', __DIR__.'|'.BASE),0,32);
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir))) {
        throw new RuntimeException('ساخت پوشه خصوصی نشست ممکن نیست.');
    }
    $real=realpath($dir);
    $root=realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($real===false || !is_writable($real)) throw new RuntimeException('مسیر نشست قابل نوشتن نیست.');
    if ($root!==false) {
        $a=strtolower(str_replace('\\','/',$real)); $b=rtrim(strtolower(str_replace('\\','/',$root)),'/');
        if ($a===$b || str_starts_with($a,$b.'/')) throw new RuntimeException('پوشه نشست باید خارج از مسیر عمومی وب باشد.');
    }
    @chmod($real,0700);
    if (DIRECTORY_SEPARATOR==='/') {
        clearstatcache(true,$real);
        if ((fileperms($real)&0077)!==0 || (function_exists('posix_geteuid') && fileowner($real)!==posix_geteuid())) {
            throw new RuntimeException('پوشه نشست باید خصوصی و متعلق به کاربر اجرای PHP باشد.');
        }
    }
    return $real;
}
function ensureJar(string $jar): void {
    if (is_link($jar)) throw new RuntimeException('مسیر کوکی نامعتبر است.');
    if (!file_exists($jar)) {
        $f=@fopen($jar,'x');
        if ($f===false) throw new RuntimeException('ساخت فایل کوکی ممکن نیست.');
        fclose($f);
    }
    @chmod($jar,0600);
}
function requestRemote(string $route, string $jar, ?array $post=null): array {
    for ($i=0;$i<6;$i++) {
        if (remoteRoute($route,'/',true)!==$route) throw new RuntimeException('مسیر خارج از محدوده برنامه است.');
        ensureJar($jar);
        $location = '';
        $ch = curl_init(BASE.ltrim($route,'/'));
        if ($ch===false) throw new RuntimeException('شروع cURL ناموفق بود.');
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIEFILE=>$jar, CURLOPT_COOKIEJAR=>$jar,
            CURLOPT_CONNECTTIMEOUT=>12, CURLOPT_TIMEOUT=>35, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_ENCODING=>'', CURLOPT_USERAGENT=>'Filmju Personal PHP Client/2.0',
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HEADERFUNCTION=>static function($ch,$line) use (&$location) {
                if (stripos($line,'Location:')===0) $location=trim(substr($line,9));
                return strlen($line);
            }
        ]);
        if ($post!==null) curl_setopt_array($ch,[CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>preg_replace('/%5B[0-9]+%5D/i','%5B%5D',http_build_query($post,'','&',PHP_QUERY_RFC3986)),
            CURLOPT_REFERER=>BASE.(in_array(pathOf($route),AUTH_PATHS,true)?'login':ltrim($route,'/'))]);
        $body=curl_exec($ch);
        $failed=$body===false;
        $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        curl_setopt($ch,CURLOPT_COOKIELIST,'FLUSH');
        unset($ch);
        @chmod($jar,0600);
        if ($failed) throw new RuntimeException('ارتباط امن با سایت اصلی برقرار نشد.');
        if ($code>=300 && $code<400 && $location!=='') {
            $next=remoteRoute($location,$route,true);
            if ($next===null) throw new RuntimeException('سایت اصلی به مسیری خارج از محدوده برنامه هدایت کرد.');
            if (in_array($code,[307,308],true) && $post!==null && pathOf($next)!==pathOf($route)) {
                throw new RuntimeException('ارسال مجدد فرم به مسیر دیگر مجاز نیست.');
            }
            if (!in_array($code,[307,308],true)) $post=null;
            $route=$next;
            continue;
        }
        if ($code===401) return ['body'=>'','route'=>'/login','status'=>$code];
        if ($code>=400 || $code===0) throw new RuntimeException('پاسخ سایت اصلی: HTTP '.$code);
        return ['body'=>(string)$body,'route'=>$route,'status'=>$code];
    }
    throw new RuntimeException('تعداد تغییر مسیرهای سایت اصلی بیش از حد مجاز است.');
}
function parseHtml(string $html): DOMDocument {
    $d=new DOMDocument();
    @$d->loadHTML('<?xml encoding="UTF-8">'.($html!==''?$html:'<html></html>'),
        LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    return $d;
}
function hasClass(DOMElement $node,string $class): bool {
    return in_array($class,preg_split('/\s+/',trim($node->getAttribute('class'))) ?: [],true);
}
function isAuthenticated(array $res): bool {
    if (in_array(pathOf($res['route']),AUTH_PATHS,true)) return false;
    $d=parseHtml($res['body']); $x=new DOMXPath($d);
    foreach ($x->query('//a[@href]') as $a) {
        $href=trim($a->getAttribute('href'));
        if (preg_match('~^(?:(?:https?://tdmmo\.xyz)?/)?logout(?:\.php)?(?:[?#].*)?$~iD',$href)) return true;
    }
    return false;
}
function isLoginPage(array $res): bool {
    if (in_array(pathOf($res['route']),AUTH_PATHS,true)) return true;
    $x=new DOMXPath(parseHtml($res['body']));
    return $x->query('//form[.//input[@name="mobile"] and .//input[@name="password"]]')->length>0
        || (stripos($res['body'],'form-login')!==false && $x->query('//*[@id="result"]')->length>0);
}
function cleanFormData(array $data): array {
    foreach (array_keys($data) as $key) {
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$key) || in_array($key,[
            'r','_csrf','_login','_newcaptcha','mobile','password','captcha','refresh_acc','logout'
        ],true)) unset($data[$key]);
    }
    return $data;
}
function mergeQuery(string $route,array $fields): string {
    if (!$fields) return $route;
    $p=parse_url($route); $old=[];
    parse_str($p['query'] ?? '',$old);
    $q=http_build_query(array_replace($old,$fields),'','&',PHP_QUERY_RFC3986);
    return pathOf($route).($q!==''?'?'.$q:'');
}
function filterRoute(array $data): string {
    $pick=static function(string $key,array $allowed,string $default) use ($data): string {
        $v=scalar($data[$key]??''); return in_array($v,$allowed,true)?$v:$default;
    };
    $ids=static function(string $key) use ($data): string {
        $v=$data[$key]??[]; if (!is_array($v)) $v=[$v];
        return implode(',',array_unique(array_filter(array_map('scalar',$v),static fn($x)=>ctype_digit($x))));
    };
    $year=static function(string $key) use ($data): string { $v=trim(scalar($data[$key]??'')); return preg_match('/^[0-9]{4}$/D',$v)?$v:''; };
    return '/list?'.http_build_query([
        't'=>$pick('type',['all','movie','serie'],'all'), 'd'=>$pick('dub',['A','T','F','B'],'A'),
        'g'=>$ids('genres'), 'c'=>$ids('countryes'),
        'imdb'=>$pick('imdb',array_merge(['all'],array_map(static fn($n)=>number_format($n/2,1,'.',''),range(2,19))),'all'),
        'yf'=>$year('yf'),'yt'=>$year('yt'),
        'sort'=>$pick('sort_by',['NewMovie','YearNew','YearOld','ImdbLager','ImdbSmall','OldMovie'],'NewMovie'),'ref'=>'filters'
    ],'','&',PHP_QUERY_RFC3986);
}
function newChallenge(string $pending): string {
    if (is_file($pending)) @unlink($pending);
    requestRemote('/login',$pending);
    requestRemote('/form-login',$pending);
    $bytes=requestRemote('/captcha',$pending)['body'];
    $info=@getimagesizefromstring($bytes);
    if (!$info || !in_array($info['mime'],['image/png','image/jpeg','image/gif'],true) || strlen($bytes)>500000) {
        throw new RuntimeException('تصویر سوال امنیتی دریافت نشد.');
    }
    return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
}
function imageUrl(string $source,string $current): ?string {
    $source=trim($source);
    $p=originParts($source);
    if ($p===null) return null;
    if (isset($p['scheme']) && !in_array(strtolower($p['scheme']),['http','https'],true)) return null;
    if (isset($p['host'])) {
        if (!in_array(strtolower($p['host']),IMAGE_HOSTS,true) || isset($p['port'])) return null;
        if (str_starts_with($source,'//')) return 'https:'.$source;
        return $source;
    }
    if (isset($p['scheme']) || empty($p['path'])) return null;
    // Public static images only; no forwarding of account cookies or captcha.
    $path='/'.ltrim($p['path'],'/');
    if (!preg_match('~^/(?:images|img|pic-list|app-pic)/[a-zA-Z0-9._/-]+\.(?:png|jpe?g|gif|webp|avif|ico)$~iD',$path)
        || str_contains($path,'..')) return null;
    return BASE.ltrim($path,'/').(isset($p['query'])?'?'.$p['query']:'');
}
function skipNode(DOMElement $n): bool {
    $tag=strtolower($n->tagName);
    if (in_array($tag,['script','style','link','meta','base','iframe','frame','object','embed','svg','noscript','template','audio','video','source'],true)) return true;
    $names=$n->getAttribute('id').' '.$n->getAttribute('class');
    // The account drawer shown in the screenshot is removed entirely.
    if (preg_match('/(?:^|\s)(?:DrMenu\S*|HToolBat|toolbar|BottomNavigation\S*|account(?:[-_]\S+)?|profile(?:[-_]\S+)?|user[-_](?:info|menu|profile)\S*)(?:\s|$)/i',$names)) return true;
    return false;
}
function allowedClasses(DOMElement $n): string {
    $allowed=['counteiner','vitrin_head_rows','vitrin_title_rows','vitrin_line_main','vitrin_hr',
        'vitrin_btn_load_more','scrolly','scrolly_actor_Height','movie_item','movie_item_img',
        'movie_item_title','movie_item_year','movie_item_imdb','actor_item_Height','actor_item_imgHeight',
        'actor_item_nowarp','actor_act','imgRunded','pagination','page-item','page-link','active',
        'MovieList','movie_list','movies','list','grid','row','container','form-control','DivOptionFilter','DivOptionFilterBtn','item_pop_genre'];
    return implode(' ',array_intersect(preg_split('/\s+/',trim($n->getAttribute('class'))) ?: [],$allowed));
}
function children(DOMNode $node,string $route,bool $inForm=false): string {
    $out='';
    foreach ($node->childNodes as $child) $out.=renderNode($child,$route,$inForm);
    return $out;
}
// Treat original HTML as untrusted data. No source scripts, CSS, handlers or cookies
// are exposed to the browser. All visible links go through this local index.
function renderNode(DOMNode $node,string $route,bool $inForm=false): string {
    if ($node instanceof DOMText) return e($node->nodeValue);
    if (!$node instanceof DOMElement || skipNode($node)) return '';
    $tag=strtolower($node->tagName);
    $classes=allowedClasses($node);
    $attrs=$classes!==''?' class="'.e($classes).'"':'';
    if ($node->hasAttribute('id') && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$node->getAttribute('id'))) $attrs.=' id="content-'.e($node->getAttribute('id')).'"';
    if ($tag==='a') {
        $href=trim($node->getAttribute('href'));
        // Do not show account, subscription, support, or sign-out actions.
        if (preg_match('~(?:^|/)(?:logout|login|buy-acc|tikets|signup|account|profile)(?:\.php)?(?:[?#/]|$)~i',$href)) return '';
        if (preg_match('/^#[a-zA-Z0-9_-]{1,100}$/D',$href)) return '<a'.$attrs.' href="#content-'.e(substr($href,1)).'">'.children($node,$route,$inForm).'</a>';
        $dest=remoteRoute($href,$route);
        return $dest!==null?'<a'.$attrs.' href="'.e(localUrl($dest)).'">'.children($node,$route,$inForm).'</a>':children($node,$route,$inForm);
    }
    if ($tag==='img') {
        $src=imageUrl($node->getAttribute('src'),$route) ?? imageUrl($node->getAttribute('data-src'),$route);
        if ($src===null) return '';
        return '<img'.$attrs.' src="'.e($src).'" alt="'.e($node->getAttribute('alt')).'" loading="lazy" referrerpolicy="no-referrer">';
    }
    if ($tag==='form') {
        $action=trim($node->getAttribute('action'));
        $dest=$action===''?$route:remoteRoute($action,$route);
        if ($dest===null) return '';
        $method=strtolower($node->getAttribute('method'))==='post'?'post':'get';
        if ($method==='post' && !in_array(pathOf($dest),QUERY_POST_PATHS,true)) return '';
        $hidden='<input type="hidden" name="r" value="'.e($dest).'">';
        if ($method==='post') $hidden.='<input type="hidden" name="_csrf" value="'.e($_SESSION['csrf']).'">';
        return '<form'.$attrs.' action="'.($method==='post'?e(localUrl($dest)):'').'" method="'.$method.'">'.$hidden.children($node,$route,true).'</form>';
    }
    if (in_array($tag,['input','select','textarea','button'],true)) {
        if (!$inForm) return '';
        $name=$node->getAttribute('name');
        if ($name!=='' && (!preg_match('/^[A-Za-z0-9_-]{1,80}(?:\[\])?$/D',$name)
            || in_array($name,['r','_csrf','_login','_newcaptcha','mobile','password','captcha','refresh_acc','logout'],true))) return '';
        if ($name!=='') $attrs.=' name="'.e($name).'"';
        foreach (['placeholder','value','min','max','step','maxlength'] as $key) {
            if ($node->hasAttribute($key)) $attrs.=' '.$key.'="'.e($node->getAttribute($key)).'"';
        }
        foreach (['required','checked','selected','multiple','readonly','disabled'] as $key) {
            if ($node->hasAttribute($key)) $attrs.=' '.$key;
        }
        if ($tag==='input') {
            $type=strtolower($node->getAttribute('type') ?: 'text');
            if (!in_array($type,['text','search','number','hidden','radio','checkbox','submit','date','range','reset'],true)) return '';
            return '<input type="'.$type.'"'.$attrs.'>';
        }
        if ($tag==='button') return '<button type="submit"'.$attrs.'>'.children($node,$route,true).'</button>';
        return '<'.$tag.$attrs.'>'.children($node,$route,true).'</'.$tag.'>';
    }
    if ($tag==='option' || $tag==='optgroup') {
        if (!$inForm) return '';
        foreach (['value','label'] as $key) if ($node->hasAttribute($key)) $attrs.=' '.$key.'="'.e($node->getAttribute($key)).'"';
        foreach (['selected','disabled'] as $key) if ($node->hasAttribute($key)) $attrs.=' '.$key;
        return '<'.$tag.$attrs.'>'.children($node,$route,true).'</'.$tag.'>';
    }
    if ($tag==='label' && $node->hasAttribute('for')) $attrs.=' for="content-'.e($node->getAttribute('for')).'"';
    if (in_array($tag,['br','hr'],true)) return '<'.$tag.'>';
    if (in_array($tag,['div','section','article','main','aside','header','footer','nav','span','p','h1','h2','h3','h4','h5','h6',
        'b','strong','i','em','small','s','u','ul','ol','li','table','thead','tbody','tfoot','tr','th','td','caption','label',
        'fieldset','legend','details','summary','dl','dt','dd','blockquote','pre','code','center','figure','figcaption'],true)) {
        if (in_array($tag,['td','th'],true)) foreach (['colspan','rowspan'] as $key) if (preg_match('/^[1-9][0-9]?$/D',$node->getAttribute($key))) $attrs.=' '.$key.'="'.e($node->getAttribute($key)).'"';
        return '<'.$tag.$attrs.'>'.children($node,$route,$inForm).'</'.$tag.'>';
    }
    return children($node,$route,$inForm);
}
function renderCatalog(string $html,string $route): string {
    $d=parseHtml($html); $x=new DOMXPath($d);
    // Original main container, not the account drawer or source navigation chrome.
    $root=$x->query('//*[contains(concat(" ",normalize-space(@class)," ")," counteiner ")]')->item(0)
        ?: $x->query('//body')->item(0);
    if (!$root) return '';
    if (in_array(pathOf($route),['/','/index','/index.php'],true)) {
        $out='';
        // Home has paired section heading + card row. Preserve every section and its
        // "see more" link (including actors) but not advertising/account chrome.
        foreach ($x->query('.//*[contains(concat(" ",normalize-space(@class)," ")," vitrin_head_rows ")]',$root) as $heading) {
            $out.='<section class="shelf">'.renderNode($heading,$route);
            $next=$heading->nextSibling;
            while ($next && !($next instanceof DOMElement)) $next=$next->nextSibling;
            if ($next instanceof DOMElement && hasClass($next,'scrolly')) $out.=renderNode($next,$route);
            $out.='</section>';
        }
        if ($out!=='') return $out;
    }
    if (in_array(pathOf($route), ['/filters','/filters.php'],true)) {
        $form=$x->query('.//form[.//select[@name="genres[]"]]',$root)->item(0);
        if ($form) {
            $out='<form class="filter-panel" method="post" action="'.e(localUrl($route)).'"><input type="hidden" name="r" value="'.e($route).'"><input type="hidden" name="_csrf" value="'.e($_SESSION['csrf']).'">';
            $labels=['type'=>'دسته','dub'=>'محتوا','genres[]'=>'ژانرها','countryes[]'=>'کشورها','imdb'=>'حداقل امتیاز','yf'=>'از سال','yt'=>'تا سال','sort_by'=>'ترتیب نمایش'];
            foreach ($labels as $name=>$label) {
                $field=$x->query('.//*[@name="'.$name.'"]',$form)->item(0); if (!$field) continue;
                $multi=$field->hasAttribute('multiple');
                $out.='<fieldset class="filter-field'.($multi?' wide':'').'"><legend>'.e($label).'</legend>';
                if ($multi) {
                    $out.='<div class="choice-grid">';
                    foreach ($x->query('.//option',$field) as $opt) $out.='<label class="choice"><input type="checkbox" name="'.e($name).'" value="'.e($opt->getAttribute('value')).'"'.($opt->hasAttribute('selected')?' checked':'').'><span>'.e($opt->textContent).'</span></label>';
                    $out.='</div><small>نتایج باید شامل همه گزینه‌های انتخاب‌شده باشند.</small>';
                } else { $fieldHtml=renderNode($field,$route,true); if ($name==='sort_by') $fieldHtml=str_replace(['روبی باکس','روبی‌باکس'], 'امتیاز کاربران',$fieldHtml); $out.=$fieldHtml; }
                $out.='</fieldset>';
            }
            return $out.'<div class="filter-footer"><button type="submit" name="submit_filter" value="جستجو کن">جستجو کن</button><a href="'.e(localUrl('/filters')).'">پاک کردن فیلترها</a></div></form>';
        }
    }
    $isFaves=in_array(pathOf($route),['/faves','/faves.php'],true);
    $isListing=true; // shared pagination detection for every catalog route
    $faveTabs='';
    if ($isFaves) {
        parse_str(parse_url($route,PHP_URL_QUERY)??'', $fq);
        $faveTabs='<nav class="fave-tabs">';
        foreach (['movie'=>'سینمایی','serie'=>'سریال'] as $ft=>$fl) $faveTabs.='<a class="'.(($fq['t']??'movie')===$ft?'selected':'').'" href="'.e(localUrl('/faves?t='.$ft)).'">'.e($fl).'</a>';
        $faveTabs.='</nav>';
        foreach (iterator_to_array($x->query('.//a[@href]',$root)) as $fa) {
            $fd=remoteRoute($fa->getAttribute('href'),$route);
            if ($fd && in_array(pathOf($fd),['/faves','/faves.php'],true) && in_array(trim($fa->textContent),['سینمایی','سریال'],true)) $fa->parentNode?->removeChild($fa);
        }
    }
    $current=[]; parse_str(parse_url($route,PHP_URL_QUERY)??'', $current);
    $contentTabs='';
    if (in_array(pathOf($route),['/list','/list.php'],true)) {
        $contentTabs='<nav class="fave-tabs content-tabs" aria-label="نوع محتوا">';
        foreach (['A'=>'همه','T'=>'دوبله','F'=>'زیرنویس','B'=>'زیرنویس جدا'] as $code=>$label) {
            $params=$current; foreach (['page','p','pg','pn','page_num','pageid','page_id','pageNumber','num','n'] as $pk) unset($params[$pk]);
            $params['d']=$code;
            $contentTabs.='<a class="'.(($current['d']??'A')===$code?'selected':'').'" href="'.e(localUrl(pathOf($route).'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986))).'">'.e($label).'</a>';
        }
        $contentTabs.='</nav>';
        foreach (iterator_to_array($x->query('.//a[@href]',$root)) as $a) {
            $dest=remoteRoute($a->getAttribute('href'),$route); $q=[];
            if ($dest && pathOf($dest)===pathOf($route)) parse_str(parse_url($dest,PHP_URL_QUERY)??'', $q);
            if (isset($q['d']) && in_array(trim($a->textContent),['همه','دوبله','زیرنویس','زیرنویس جدا'],true)) $a->parentNode?->removeChild($a);
        }
    }
    if (in_array(pathOf($route),['/search','/search.php','/s-earchcast'],true) && isset($current['q'])) {
        foreach ($x->query('.//form//input[@name="q"]',$root) as $input) $input->setAttribute('value',scalar($current['q']));
    }
    $out=children($root,$route);
    if ($isFaves && !$x->query('.//*[contains(concat(" ",normalize-space(@class)," ")," movie_item ")]',$root)->length) {
        return $faveTabs.'<div class="fave-empty"><div class="fave-symbol">☆</div><h2>هنوز اثری نشان نکرده‌اید</h2><p>فیلم‌ها و سریال‌های مورد علاقه شما در این بخش نمایش داده می‌شوند.</p><div><a href="'.e(localUrl('/list?t=movie&d=A')).'">مشاهده فیلم‌ها</a><a href="'.e(localUrl('/list?t=serie&d=A')).'">مشاهده سریال‌ها</a></div></div>';
    }
    if ($isListing) {
        $key=null; $current=[]; parse_str(parse_url($route,PHP_URL_QUERY)??'', $current);
        foreach ($x->query('.//a[@href]',$root) as $a) {
            $dest=remoteRoute($a->getAttribute('href'),$route); if (!$dest || pathOf($dest)!==pathOf($route)) continue;
            $q=[];parse_str(parse_url($dest,PHP_URL_QUERY)??'', $q);
            foreach (['page','p','pg','pn','page_num','pageid','page_id','pageNumber','num','n'] as $k) if (isset($q[$k]) && ctype_digit(scalar($q[$k]))) {$key=$k;break 2;}
        }
        if ($key===null) {
            foreach ($x->query('.//a[@href]',$root) as $a) {
                if (!preg_match('/صفحه\s*(?:بعد|قبل)|^\s*[0-9]+\s*$/u',trim($a->textContent))) continue;
                $dest=remoteRoute($a->getAttribute('href'),$route); if (!$dest || pathOf($dest)!==pathOf($route)) continue;
                $q=[]; parse_str(parse_url($dest,PHP_URL_QUERY)??'', $q);
                foreach ($q as $k=>$v) if (ctype_digit(scalar($v)) && !in_array($k,['t','d','g','c','m','id','imdb','yf','yt'],true) && (!isset($current[$k]) || $current[$k]!==$v)) {$key=$k;break 2;}
            }
        }
        $max=0;
        $pageText=strtr($root->textContent,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
        if (preg_match('/شماره\s*صفحه\s*بین\s*1\s*تا\s*([0-9]+)/u',$pageText,$m)) $max=(int)$m[1];
        elseif (preg_match('/کل\s*صفحات[^:：]*[:：]\s*([0-9]+)/u',$pageText,$m)) $max=(int)$m[1];
        if ($key===null && $max>0) {
            foreach ($x->query('.//form//input[@name]',$root) as $field) {
                $k=$field->getAttribute('name');
                if (preg_match('/^(?:page.*|p|pg|pn|num|n)$/iD',$k)) {$key=$k;break;}
            }
            if ($key===null) foreach (['page','p','pg','pn','page_num','pageid','page_id','pageNumber','num','n'] as $k) if (isset($current[$k])) {$key=$k;break;}
            if ($key===null && $max>1) $key='page';
        }
        if ($key!==null || $max>0) {
            $n=max(1,(int)($current[$key??'page']??1));
            foreach (iterator_to_array($x->query('.//a[@href] | .//form | .//text()',$root)) as $old) {
                $remove=false;
                if ($old instanceof DOMText) $remove=(bool)preg_match('/کل\s*صفحات|شماره\s*صفحه\s*بین|هرگونه\s*کپی|^\s*(?:[0-9۰-۹]+|صفحه\s*(?:بعد|قبل))\s*$/u',trim($old->nodeValue));
                elseif ($old instanceof DOMElement && $old->tagName==='a') {
                    $dest=remoteRoute($old->getAttribute('href'),$route); $oq=[];
                    if ($dest && pathOf($dest)===pathOf($route)) {parse_str(parse_url($dest,PHP_URL_QUERY)??'', $oq); $remove=($key!==null && isset($oq[$key])) || ($max>0 && preg_match('/^\s*(?:[0-9۰-۹]+|صفحه\s*(?:بعد|قبل))\s*$/u',$old->textContent));}
                } elseif ($old instanceof DOMElement) $remove=($key!==null && $x->query('.//input[@name="'.$key.'"]',$old)->length>0);
                if ($remove && $old->parentNode) $old->parentNode->removeChild($old);
            }
            $out=children($root,$route);
            if ($max===1 || $key===null) return $faveTabs.$contentTabs.$out;
            $out.='<nav class="page-nav" aria-label="صفحه بندی">';
            foreach(array_unique(array_merge([1],range(max(1,$n-3),$max?min($max,$n+3):$n+3),$max?[$max]:[])) as $i) $out.='<a class="'.($i===$n?'selected':'').'" href="'.e(localUrl(mergeQuery($route,[$key=>$i]))).'">'.$i.'</a>';
            $out.='<form method="get"><input type="hidden" name="r" value="'.e($route).'"><label>رفتن به صفحه <input type="number" name="'.e($key).'" min="1" '.($max?'max="'.$max.'"':'').' value="'.$n.'" required></label><button>برو</button></form></nav>';
        }
    }
    return $faveTabs.$contentTabs.$out;
}

/* --- Detail view and official media-link resolver (tdmmo.xyz only) --- */
function mediaEndpoint(string $href): ?string {
    $href=trim($href);
    $p=originParts($href);
    if ($p===null) return null;
    if (isset($p['scheme']) && strtolower($p['scheme'])!=='https') return null;
    if (isset($p['host']) && strtolower($p['host'])!=='tdmmo.xyz') return null;
    if (isset($p['scheme']) && !isset($p['host'])) return null;
    if (isset($p['port']) && (int)$p['port']!==443) return null;
    if (isset($p['fragment'])) return null;
    $path='/'.ltrim($p['path']??'','/');
    if ($path!=='/play' || empty($p['query'])) return null;
    // Accept the official playback action only, not arbitrary routes/actions.
    $query=$p['query'];
    $values=[];
    foreach(explode('&',$query) as $part) {
        $kv=explode('=',$part,2);
        if (rawurldecode($kv[0])==='a') $values[]=rawurldecode($kv[1]??'');
    }
    parse_str($query,$parsed);
    if ($values!==['p'] || ($parsed['a']??null)!=='p') return null;
    return '/play?'.$query;
}
function directMedia(string $location): array {
    $location=trim($location);
    if ($location==='' || strlen($location)>8192 || preg_match('/[\x00-\x20\x7f]/',$location)) {
        throw new RuntimeException('آدرس فایل در پاسخ سایت معتبر نیست.');
    }
    // Preserve the signed query exactly. The extension removes vlc:// to get HTTP.
    // A literal escaped dot in the file path (not the query) is normalized.
    $isVlc=stripos($location,'vlc://')===0;
    $raw=$isVlc?'http://'.substr($location,6):$location;
    $parts=explode('?',$raw,2);
    $parts[0]=str_replace('\\.','.',$parts[0]);
    $url=implode('?',$parts);
    $p=originParts($url);
    if ($p===null || !isset($p['scheme'],$p['host'])
        || !in_array(strtolower($p['scheme']),['http','https'],true)) {
        throw new RuntimeException('آدرس رسانه معتبر نیست؛ فقط HTTP و HTTPS پذیرفته می‌شوند.');
    }
    // Read expiration for display only; do not reconstruct, decode or change the signature.
    $params=[];
    parse_str($p['query']??'',$params);
    $expire=scalar($params['expire']??'');
    $expires=null;
    if (preg_match('/^[0-9]{1,12}$/D',$expire)) {
        $expires=(int)$expire;
        if ($expires<=time()) throw new RuntimeException('اعتبار لینک به پایان رسیده است. دوباره دریافت کنید.');
    }
    $vlc=$isVlc?'vlc://'.substr($url,7):(strtolower($p['scheme'])==='http'?'vlc://'.substr($url,7):'');
    return ['url'=>$url,'vlc'=>$vlc,'expires'=>$expires,'format'=>strtolower(pathinfo($p['path']??'',PATHINFO_EXTENSION))];
}
function mediaTicket(string $endpoint,string $filmRoute): string {
    $_SESSION['media_tickets']??=[];
    $now=time();
    foreach($_SESSION['media_tickets'] as $key=>$record) {
        if (($record['until']??0)<$now) unset($_SESSION['media_tickets'][$key]);
    }
    // Bounded per-browser store, with no direct media URLs or signature cache.
    while(count($_SESSION['media_tickets'])>=2500) array_shift($_SESSION['media_tickets']);
    $id=bin2hex(random_bytes(16));
    $_SESSION['media_tickets'][$id]=['endpoint'=>$endpoint,'film'=>$filmRoute,'until'=>$now+7200];
    return $id;
}
function resolveOfficialMedia(string $endpoint,string $filmRoute,string $jar): array {
    if (mediaEndpoint($endpoint)!==$endpoint || remoteRoute($filmRoute)!==$filmRoute
        || !in_array(pathOf($filmRoute),['/movie','/movie.php'],true)) {
        throw new RuntimeException('درخواست پخش نامعتبر است.');
    }
    if (!is_file($jar) || is_link($jar)) throw new RuntimeException('نشست معتبر پیدا نشد؛ صفحه فیلم را دوباره باز کنید.');
    ensureJar($jar);
    $location='';
    $size=0;
    $ch=curl_init(BASE.ltrim($endpoint,'/'));
    if ($ch===false) throw new RuntimeException('شروع درخواست پخش ناموفق بود.');
    curl_setopt_array($ch,[
        CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar,
        CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_ENCODING=>'',CURLOPT_USERAGENT=>'Filmju Personal PHP Client/3.0',
        CURLOPT_REFERER=>BASE.ltrim($filmRoute,'/'),
        CURLOPT_HEADERFUNCTION=>static function($ch,$line) use (&$location) {
            if (preg_match('/^HTTP\//i',$line)) $location='';
            if (stripos($line,'Location:')===0) $location=trim(substr($line,9));
            return strlen($line);
        },
        // No media is downloaded/proxied. Limit incidental response bodies.
        CURLOPT_WRITEFUNCTION=>static function($ch,$chunk) use (&$size) {
            $size+=strlen($chunk);
            return $size<=32768?strlen($chunk):0;
        }
    ]);
    $result=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    curl_setopt($ch,CURLOPT_COOKIELIST,'FLUSH');
    unset($ch);
    @chmod($jar,0600);
    if (in_array($status,[401,402,403],true)) throw new RuntimeException('سایت اصلی دسترسی پخش را تأیید نکرد (HTTP '.$status.'). مجوز حساب را بررسی کنید.');
    if ($status>=300 && $status<400 && $location!=='') {
        if (preg_match('~(?:^|/)login(?:\.php)?(?:[/?#]|$)~i',$location)) {
            throw new RuntimeException('نشست منقضی شده است. صفحه فیلم را دوباره باز کنید.');
        }
        return directMedia($location);
    }
    if ($status>=400) throw new RuntimeException('پاسخ سایت به درخواست پخش: HTTP '.$status);
    if ($result===false && $status===0) throw new RuntimeException('دریافت پاسخ پخش از سایت اصلی ناموفق بود.');
    throw new RuntimeException('سایت برای این نسخه لینک مستقیم ارائه نکرد. مجوز یا وضعیت پخش را در مبدأ بررسی کنید.');
}
function handleMediaAjax(): void {
    header('Content-Type: application/json; charset=UTF-8');
    $lock=null;
    try {
        if (($_SERVER['REQUEST_METHOD']??'GET')!=='POST'
            || !hash_equals($_SESSION['csrf'],scalar($_POST['_csrf']??''))) {
            throw new RuntimeException('درخواست نامعتبر است. صفحه را تازه کنید.');
        }
        $id=scalar($_POST['ticket']??'');
        $ticket=$_SESSION['media_tickets'][$id]??null;
        if (!is_array($ticket) || ($ticket['until']??0)<time()) throw new RuntimeException('فهرست این صفحه منقضی شده است. صفحه فیلم را تازه کنید.');
        $endpoint=scalar($ticket['endpoint']??'');
        $film=scalar($ticket['film']??'');
        $dir=privateDirectory();
        $jar=$dir.DIRECTORY_SEPARATOR.'account.cookies';
        $lockPath=$dir.DIRECTORY_SEPARATOR.'account.lock';
        if (is_link($lockPath)) throw new RuntimeException('قفل نشست نامعتبر است.');
        $lock=@fopen($lockPath,'c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new RuntimeException('نشست موقتاً مشغول است.');
        $data=resolveOfficialMedia($endpoint,$film,$jar);
        echo json_encode(['ok'=>true,'media'=>$data],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch(Throwable $ex) {
        http_response_code(400);
        echo json_encode(['ok'=>false,'error'=>$ex instanceof RuntimeException?$ex->getMessage():'خطای دریافت لینک پخش.'],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    } finally {
        if (is_resource($lock)) {flock($lock,LOCK_UN);fclose($lock);}
    }
}
function plainText($s): string {
    $s=scalar($s);
    $s=str_replace(["\xc2\xa0","\r","\n","\t"],[' ',' ',' ',' '],$s);
    return trim(preg_replace('/\s+/u',' ',$s)??$s);
}
function textLength(string $s): int {return function_exists('mb_strlen')?mb_strlen($s,'UTF-8'):strlen($s);}
function limitedText(string $s,int $limit): string {
    if (textLength($s)<=$limit) return $s;
    return (function_exists('mb_substr')?mb_substr($s,0,$limit,'UTF-8'):substr($s,0,$limit)).'…';
}
function firstText(DOMXPath $x,array $paths,?DOMNode $context=null): string {
    foreach($paths as $p) {
        $node=$x->query($p,$context)->item(0);
        if ($node) {
            $v=plainText($node instanceof DOMAttr?$node->value:$node->textContent);
            if ($v!=='') return $v;
        }
    }
    return '';
}
function hasClassExpr(string $c): string {return 'contains(concat(" ",normalize-space(@class)," ")," '.$c.' ")';}
function metadataValue(DOMXPath $x,DOMNode $root,string $label,int $limit=170): string {
    $colon='[：:]\s*';
    $all='نام\s*(?:اصلی|فارسی)|(?:imdb|IMDb|آی\s*ام\s*دی\s*بی)|ژانر|موضوع|کشور|محصول|سال\s*تولید|سال|کارگردان|بازیگران|خلاصه\s*داستان|مدت\s*زمان|نظرات|لیست\s*(?:دانلود|پخش\s*آنلاین)|پخش\s*تریلر';
    $pattern='/^\s*(?:'.$label.')\s*'.$colon.'(.*)$/iu';
    $candidates=[];
    foreach($x->query('.//*[self::div or self::p or self::li or self::span or self::dt or self::dd or self::td or self::strong or self::b or self::h2 or self::h3 or self::h4 or self::section]',$root) as $n) {
        $s=plainText($n->textContent);
        if ($s==='' || textLength($s)>$limit+350 || !preg_match($pattern,$s,$m)) continue;
        $value=trim($m[1]);
        if ($value==='') {
            // A label may be followed by a separate text node or element.
            $next=$n->nextSibling;
            while ($next && plainText($next->textContent)==='') $next=$next->nextSibling;
            if ($next) $value=plainText($next->textContent);
        }
        $value=preg_split('/\s*(?:'.$all.')\s*'.$colon.'/iu',$value,2)[0]??'';
        $value=trim(preg_replace('/^[:：]\s*|\s*[:：]$/u','',$value)??$value);
        if ($value!=='' && textLength($value)<=$limit && !preg_match('/(?:نصب\s*کنید|رزرو\s*تبلیغ|پخش\s*تریلر)/u',$value)) {
            $candidates[]=$value;
        }
    }
    if (!$candidates) return '';
    // The most local label/value pair avoids grabbing the rest of the page.
    usort($candidates,static fn($a,$b)=>textLength($a)<=>textLength($b));
    return $candidates[0];
}
function detailLines(DOMNode $node): string {
    if ($node instanceof DOMText) return $node->nodeValue;
    if (!$node instanceof DOMElement) return '';
    $tag=strtolower($node->tagName);
    if ($tag==='br') return "\n";
    if (in_array($tag,['script','style','img','iframe','video'],true)) return '';
    $out='';
    foreach($node->childNodes as $child) $out.=detailLines($child);
    return in_array($tag,['p','div','li','section'],true)?$out."\n":$out;
}
function exactMetadata(DOMXPath $x,DOMNode $root): array {
    $data=[];
    $desc=$x->query('.//*['.hasClassExpr('DetitlesDes').']',$root)->item(0);
    $key=null;
    if ($desc) {
        $lines=preg_split('/\R/u',detailLines($desc))?:[];
        foreach($lines as $line) {
            $line=plainText($line);
            if ($line==='') continue;
            if (preg_match('/^(نام\s*اصلی|نام\s*فارسی|ژانر|موضوع|کشور|محصول|سال\s*تولید|سال|رده\s*سنی|کارگردان|ستارگان|بازیگران|خلاصه\s*داستان|مدت\s*زمان)\s*[:：]\s*(.*)$/u',$line,$m)) {
                $key=match(plainText($m[1])) {
                    'نام اصلی'=>'original','نام فارسی'=>'name','ژانر','موضوع'=>'genre','کشور'=>'country',
                    'محصول'=>'product','سال','سال تولید'=>'year','رده سنی'=>'age','کارگردان'=>'director',
                    'ستارگان','بازیگران'=>'actors','خلاصه داستان'=>'summary','مدت زمان'=>'runtime',default=>null
                };
                if ($key!==null) $data[$key]=plainText($m[2]);
                continue;
            }
            if (preg_match('/^\(?\s*نسخه\s*پرده\s*(?:ای|‌ای)?\s*\)?$/u',$line)) {
                $data['note']=$line;continue;
            }
            if ($key==='summary' && preg_match('/^(?:برای\s*تماشای\s*قسمت\s*دیگر|برای\s*دریافت\s*لینک|جهت\s*دانلود)/u',$line)) {
                $key=null;continue;
            }
            if ($key!==null && (($data[$key]??'')==='' || $key==='summary')) {
                $data[$key]=trim(($data[$key]??'').' '.$line);
            }
        }
    }
    foreach($x->query('.//*['.hasClassExpr('DetilesTitlesSmall').']',$root) as $n) {
        $text=plainText($n->textContent);
        if (preg_match('/([0-9۰-۹٠-٩]+(?:[.٫][0-9۰-۹٠-٩]+)?)\s*[:：]\s*imdb|imdb\s*[:：]\s*([0-9۰-۹٠-٩]+(?:[.٫][0-9۰-۹٠-٩]+)?)/iu',$text,$m)) {
            $data['rating']=($m[1]??'')!==''?$m[1]:($m[2]??'');
        } elseif (preg_match('/^(ژانر|کشور)\s*[:：]\s*(.*)$/u',$text,$m)) {
            $k=$m[1]==='ژانر'?'genre':'country';
            if (empty($data[$k])) $data[$k]=plainText($m[2]);
        }
    }
    foreach($data as $k=>$v) $data[$k]=limitedText($v,$k==='summary'?2200:($k==='actors'?450:200));
    return $data;
}
function relatedDetailShelf(DOMXPath $x,DOMNode $root,string $route,string $kind): string {
    foreach($x->query('.//*['.hasClassExpr('vitrin_head_rows').']',$root) as $heading) {
        $title=plainText($heading->textContent);
        if ($kind==='actors' && $title!=='بازیگران') continue;
        if ($kind==='related' && !preg_match('/شاید\s*این\s*موارد\s*را\s*پسند\s*کنید|پیشنهادهای\s*مشابه|فیلمهای\s*مشابه/u',$title)) continue;
        $sibling=$heading->nextSibling;
        while ($sibling && !($sibling instanceof DOMElement)) $sibling=$sibling->nextSibling;
        if (!$sibling instanceof DOMElement || !hasClass($sibling,'scrolly')) continue;
        $cards=renderNode($sibling,$route);
        if (trim(strip_tags($cards))==='') continue;
        $label=$kind==='actors'?'بازیگران و عوامل':'پیشنهادهای مشابه';
        return '<section class="detail-section detail-shelf"><div class="section-heading"><h2>'.e($label).'</h2></div>'.$cards.'</section>';
    }
    return '';
}
function exactComments(DOMXPath $x,DOMNode $root): ?array {
    $list=$x->query('.//*[@id="ListCooments"]',$root)->item(0);
    if (!$list) return null;
    $rows=[];
    foreach($x->query('.//*['.hasClassExpr('CommnetBox').']',$list) as $box) {
        $heads=$x->query('.//*['.hasClassExpr('CommnetBoxTop').']',$box);
        $bodyNode=$x->query('.//*['.hasClassExpr('CommnetDes').']',$box)->item(0);
        $name=plainText($heads->item(0)?->textContent??'');
        $date=plainText($heads->item(1)?->textContent??'');
        $body=plainText($bodyNode?->textContent??'');
        if ($name==='' || $body==='' || $name==='پیام مدیر اپ'
            || preg_match('/(?:رزرو\s*تبلیغ|جهت\s*ورود\s*روی\s*لینک|سایت\s*معرفی\s*فیلم)/u',$body)) continue;
        $rows[]=['name'=>limitedText($name,80),'date'=>limitedText($date,45),'body'=>limitedText($body,2000)];
        if (count($rows)>=100) break;
    }
    return $rows;
}

function detailPoster(DOMXPath $x,DOMNode $root,string $title,string $route): string {
    $choices=[];
    foreach($x->query('.//img[@src or @data-src]',$root) as $img) {
        $src=imageUrl($img->getAttribute('src'),$route)??imageUrl($img->getAttribute('data-src'),$route);
        if ($src===null) continue;
        $path=(string)parse_url($src,PHP_URL_PATH);
        $hint=strtolower($img->getAttribute('class').' '.$img->getAttribute('id').' '.$img->getAttribute('alt').' '.$path);
        if (preg_match('/(?:banner|logo|avatar|icon|ads?[-_\/]|advert|install|vlc|trailer|تبلیغ)/iu',$hint)
            || !preg_match('/\.(?:jpeg|jpg|png|webp|avif)$/iD',$path)) continue;
        $score=1;
        if (preg_match('~/(?:pic-list/lists|posters?|movie-pic)/~i',$path)) $score+=60;
        if (preg_match('/(?:poster|detail|detiles|movie)/i',$hint)) $score+=30;
        if ($title!=='' && str_contains($img->getAttribute('alt'),$title)) $score+=20;
        $w=(int)$img->getAttribute('width');$h=(int)$img->getAttribute('height');
        if ($w>0 && $h>0 && $h/$w>1.2 && $h/$w<2.2) $score+=20;
        if ($w>0 && $h>0 && $w/$h>1.5) $score-=30;
        if ($score>=20 && (!isset($choices[$src]) || $choices[$src]<$score)) $choices[$src]=$score;
    }
    $og=firstText($x,['//meta[@property="og:image"]/@content']);
    $og=imageUrl($og,$route);
    if ($og!==null && preg_match('/\.(?:jpeg|jpg|png|webp|avif)$/iD',(string)parse_url($og,PHP_URL_PATH)) && !preg_match('/(?:banner|logo|advert|ads?[-_\/]|trailer)/i',$og)) $choices[$og]=max($choices[$og]??0,35);
    if (!$choices) return '';
    arsort($choices);
    return (string)array_key_first($choices);
}
function scriptJson(DOMXPath $x,string $name): ?array {
    // Read JSON values, never execute source scripts.
    foreach($x->query('//script[not(@src)]') as $node) {
        $s=$node->textContent;
        if (strlen($s)>4000000 || !preg_match('/\b(?:const|let|var)\s+'.preg_quote($name,'/').'\s*=\s*/',$s,$m,PREG_OFFSET_CAPTURE)) continue;
        $start=$m[0][1]+strlen($m[0][0]);
        $len=strlen($s);
        if ($start>=$len || !in_array($s[$start],['[','{'],true)) continue;
        $depth=0;$quote=false;$escape=false;
        for ($i=$start;$i<$len;$i++) {
            $c=$s[$i];
            if ($quote) {
                if ($escape) $escape=false;
                elseif ($c==="\\") $escape=true;
                elseif ($c==='"') $quote=false;
                continue;
            }
            if ($c==='"') {$quote=true;continue;}
            if ($c==='[' || $c==='{') $depth++;
            elseif ($c===']' || $c==='}') {
                $depth--;
                if ($depth===0) {
                    try {$v=json_decode(substr($s,$start,$i-$start+1),true,256,JSON_THROW_ON_ERROR);}
                    catch(Throwable $ignored){break;}
                    if (is_array($v)) return $v;
                    break;
                }
                if ($depth<0) break;
            }
        }
    }
    return null;
}
function appendEntry(array &$entries,array $item,string $season=''): void {
    $endpoint=mediaEndpoint(scalar($item['play']??''));
    if ($endpoint===null || isset($entries[$endpoint]) || count($entries)>=1800) return;
    $name=plainText($item['name']??'');
    $number=plainText($item['number']??'');
    $quality=plainText($item['quality']??'');
    parse_str((string)parse_url($endpoint,PHP_URL_QUERY),$mediaParams);
    $filename=scalar($mediaParams['f']??'');
    if (preg_match('/S(\d{1,3})E(\d{1,4})/i',$filename,$parts)) {
        if ($season==='') $season='فصل '.(int)$parts[1];
        if (preg_match('/(?:^|[. _-])(\d{3,4})p(?:[. _-]|$)/i',$filename,$q)) $quality=$q[1];
        $name='قسمت '.(int)$parts[2].($quality!==''?' - کیفیت : '.$quality:'');
    }
    if ($name==='' && $number!=='') $name=($season!==''?'قسمت ':'').$number;
    if ($quality!=='' && !str_contains($name,$quality)) $name.=($name!==''?' · ':'').'کیفیت '.$quality;
    $entries[$endpoint]=['endpoint'=>$endpoint,'name'=>$name!==''?limitedText($name,160):'نسخه پخش',
        'size'=>limitedText(plainText($item['size']??''),60),'season'=>limitedText(plainText($season),100)];
}
function appendAnchor(array &$entries,DOMXPath $x,DOMElement $a,string $season=''): bool {
    $ep=mediaEndpoint($a->getAttribute('href'));
    if ($ep===null) return false;
    // If the same server-issued URL appears in both initial DOM and season assignment,
    // keep one row and prefer the explicit season label.
    if (isset($entries[$ep])) {
        if ($entries[$ep]['season']==='' && $season!=='') $entries[$ep]['season']=$season;
        return true;
    }
    $name=firstText($x,['.//*['.hasClassExpr('w70').']','.//*['.hasClassExpr('quality').']'],$a);
    $size=firstText($x,['.//*['.hasClassExpr('w30').']','.//*['.hasClassExpr('size').']'],$a);
    if ($name==='') $name=plainText($a->textContent);
    if ($size==='' && preg_match('/[0-9۰-۹٠-٩.٫]+\s*(?:مگابایت|گیگابایت|مگا\s*بایت|گیگا\s*بایت|MB|GB|MiB|GiB)/iu',$name,$m)) {
        $size=$m[0];$name=trim(str_replace($size,'',$name));
    }
    appendEntry($entries,['name'=>$name,'size'=>$size,'play'=>$ep],$season);
    return isset($entries[$ep]);
}
function jsStringLiteral(string $source,int $offset): ?string {
    // Read a static, quoted JavaScript string as data (no eval / execution).
    $q=$source[$offset]??'';
    if ($q!=="'" && $q!=='"' && $q!=='`') return null;
    $out='';$len=strlen($source);
    for($i=$offset+1;$i<$len;$i++) {
        $char=$source[$i];
        if ($q==='`' && $char==='$' && ($source[$i+1]??'')==='{') return null;
        if ($char===$q) {
            // Only a standalone string assignment, not concatenation or code.
            $tail=ltrim(substr($source,$i+1,80));
            if ($tail==='' || in_array($tail[0],[';','}',')'],true)) return $out;
            return null;
        }
        if ($char==="\\") {
            if (++$i>=$len) return null;
            $next=$source[$i];
            $out.=match($next) {
                'n'=>"\n",'r'=>"\r",'t'=>"\t",
                "'",'"','\\','/'=>$next,
                default=>"\\".$next
            };
        } else $out.=$char;
        if (strlen($out)>2000000) return null;
    }
    return null;
}
function seasonAssignments(DOMXPath $x,array $options): array {
    $found=[];
    if (!$options) return $found;
    // Known tdmmo source pattern: if (selectedValue == '0') { result.innerHTML = '...'; }
    $pattern='~\\bif\\s*\\(\\s*selectedValue\\s*={2,3}\\s*([\'"])([^\'"]{1,40})\\1\\s*\\)\\s*\\{\\s*result\\s*\\.\\s*innerHTML\\s*=\\s*~i';
    foreach($x->query('//script[not(@src)]') as $script) {
        $source=$script->textContent;
        if (strlen($source)>5000000) continue;
        if (!preg_match_all($pattern,$source,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)) continue;
        foreach($matches as $m) {
            $value=$m[2][0];
            if (!isset($options[$value])) continue;
            $start=$m[0][1]+strlen($m[0][0]);
            $markup=jsStringLiteral($source,$start);
            if ($markup===null || !str_contains($markup,'play?')) continue;
            $found[$value]=($found[$value]??'').$markup;
        }
    }
    return $found;
}
function detailMediaEntries(DOMXPath $x,DOMNode $root): array {
    $entries=[];$loaded=[];$options=[];$selectedKey=null;
    $movies=scriptJson($x,'movieData');
    $series=scriptJson($x,'seriesData');
    if (is_array($movies)) foreach($movies as $item) if (is_array($item)) appendEntry($entries,$item);
    if (is_array($series)) foreach($series as $season) {
        if (!is_array($season) || !is_array($season['episodes']??null)) continue;
        $label=plainText($season['label']??'');
        foreach($season['episodes'] as $item) if (is_array($item)) appendEntry($entries,$item,$label);
    }
    foreach($x->query('.//*[@id="select"]//option',$root) as $opt) {
        $value=trim($opt->getAttribute('value'));$label=plainText($opt->textContent);
        if ($value==='' || $label==='') continue;
        $options[$value]=$label;
        if ($opt->hasAttribute('selected')) $selectedKey=$value;
    }
    if ($selectedKey===null && $options) $selectedKey=(string)array_key_first($options);
    $selected=$selectedKey!==null?($options[$selectedKey]??''):'';
    // Initial supplied HTML contains the selected season and the movie list.
    foreach($x->query('.//*[@id="result"]//a[@href]',$root) as $a) {
        if (appendAnchor($entries,$x,$a,$selected) && $selectedKey!==null) $loaded[$selectedKey]=true;
    }
    // Other seasons in tdmmo are static HTML strings embedded in the source.
    foreach(seasonAssignments($x,$options) as $key=>$markup) {
        $fragment=new DOMXPath(parseHtml($markup));
        foreach($fragment->query('//a[@href]') as $a) {
            if (appendAnchor($entries,$fragment,$a,$options[$key])) $loaded[$key]=true;
        }
    }
    // Graceful fallback for a different official page layout; only a=p is accepted.
    foreach($x->query('.//a[@href]',$root) as $a) {
        $ep=mediaEndpoint($a->getAttribute('href'));
        if ($ep!==null && !isset($entries[$ep])) appendAnchor($entries,$x,$a,$selected);
    }
    $partial=count($options)>count($loaded) && !is_array($series);
    return ['entries'=>array_values($entries),'partial'=>$partial,'season'=>$selected,'countOptions'=>count($options),'seasonOrder'=>array_values($options)];
}
function extractComments(DOMXPath $x,DOMNode $root): array {
    $exact=exactComments($x,$root);
    if ($exact!==null) return $exact;
    // Choose individual dated comments rather than echoing the raw source section.
    $rows=[];$seen=[];
    $date='[0-9۰-۹٠-٩]{4}\s*[/\-]\s*[0-9۰-۹٠-٩]{1,2}\s*[/\-]\s*[0-9۰-۹٠-٩]{1,2}';
    $time='[0-9۰-۹٠-٩]{1,2}:[0-9۰-۹٠-٩]{2}(?::[0-9۰-۹٠-٩]{2})?';
    $re='/('.$time.'\s+'.$date.'|'.$date.'\s+'.$time.'|'.$date.')/u';
    foreach($x->query('.//*[self::div or self::li or self::article or self::p or self::tr]',$root) as $n) {
        $s=plainText($n->textContent);
        if ($s==='' || textLength($s)>2000 || preg_match_all($re,$s,$matches,PREG_OFFSET_CAPTURE)!==1) continue;
        $stamp=$matches[0][0][0];$offset=$matches[0][0][1];
        $name=trim(substr($s,0,$offset));$body=trim(substr($s,$offset+strlen($stamp)));
        if ($name==='' || textLength($name)>75 || $body==='' || textLength($body)>1600
            || preg_match('/(?:رزرو\s*تبلیغ|جهت\s*ورود\s*روی\s*لینک|سایت\s*معرفی\s*فیلم|تبلیغات|نصب\s*کنید)/u',$body)) continue;
        $key=hash('sha256',$name.'|'.$stamp.'|'.$body);
        if (isset($seen[$key])) continue;
        $seen[$key]=true;
        $rows[]=['name'=>$name,'date'=>$stamp,'body'=>$body];
        if (count($rows)>=100) break;
    }
    return $rows;
}
function detailActions(array $entry,string $route): string {
    $ticket=mediaTicket($entry['endpoint'],$route);
    $out='<div class="media-card"><div class="media-info"><div class="media-type"><span class="media-dot"></span><strong>'.e($entry['display']??$entry['name']).'</strong></div>';
    if ($entry['size']!=='') $out.='<span class="media-size">'.e($entry['size']).'</span>';
    $out.='</div><div class="media-actions">';
    $actions=['vlc'=>['پخش با VLC','vlc-btn','▶'],'direct'=>['لینک مستقیم','direct-btn','↗'],'browser'=>['پخش در مرورگر','browser-btn','▷']];
    foreach($actions as $mode=>$a) {
        $out.='<button type="button" class="media-action '.e($a[1]).'" data-ticket="'.e($ticket).'" data-mode="'.e($mode).'" data-label="'.e($entry['name']).'"><span aria-hidden="true">'.e($a[2]).'</span> '.e($a[0]).'</button>';
    }
    return $out.'</div></div>';
}
function renderMovieDetail(string $html,string $route,?string &$movieTitle=null): string {
    $d=parseHtml($html);$x=new DOMXPath($d);
    $root=$x->query('//*[contains(concat(" ",normalize-space(@class)," ")," counteiner ")]')->item(0) ?: $x->query('//body')->item(0);
    if (!$root) return '';
    $fields=exactMetadata($x,$root);
    $name=firstText($x,['//*[@id="detailTitle"]','//*['.hasClassExpr('DetilesTitlesLarg').']','//*['.hasClassExpr('DetailsTitlesLarg').']']);
    if ($name==='') $name=$fields['name']??metadataValue($x,$root,'نام\s*فارسی');
    $original=$fields['original']??metadataValue($x,$root,'نام\s*اصلی');
    if ($name==='') $name=$original;
    if ($name==='') $name=firstText($x,['//meta[@property="og:title"]/@content','//title']);
    $name=limitedText($name!==''?$name:'جزئیات فیلم یا سریال',150);
    $movieTitle=$name;
    $rating=$fields['rating']??metadataValue($x,$root,'(?:imdb|آی\s*ام\s*دی\s*بی)',35);
    if ($rating!=='' && preg_match('/[0-9۰-۹٠-٩]+(?:[.٫][0-9۰-۹٠-٩]+)?/u',$rating,$m)) $rating=$m[0];else $rating='';
    $genre=$fields['genre']??metadataValue($x,$root,'ژانر|موضوع',160);
    $country=$fields['country']??metadataValue($x,$root,'کشور',100);
    $product=$fields['product']??metadataValue($x,$root,'محصول|سال\s*تولید|سال',120);
    $year=$fields['year']??''; $age=$fields['age']??''; $note=$fields['note']??'';
    if ($year==='' && preg_match('/^([0-9۰-۹]{4})\s+(.+)$/u',$product,$m)) {$year=$m[1];$product=$m[2];}
    $sameCountry=$country!=='' && str_contains(str_replace('آ','ا',$product),str_replace('آ','ا',$country));
    $director=$fields['director']??metadataValue($x,$root,'کارگردان',160);
    $actors=$fields['actors']??metadataValue($x,$root,'بازیگران|ستارگان',350);
    $runtime=$fields['runtime']??metadataValue($x,$root,'مدت\s*زمان',60);
    $summary=$fields['summary']??metadataValue($x,$root,'خلاصه\s*داستان',2200);
    $poster=detailPoster($x,$root,$name,$route);
    $media=detailMediaEntries($x,$root);
    $entries=$media['entries'];
    $comments=extractComments($x,$root);
    $out='<article class="detail-shell"><section class="detail-hero"><div class="detail-poster">';
    if ($poster!=='') $out.='<img src="'.e($poster).'" alt="'.e($name).'" referrerpolicy="no-referrer" loading="eager">';
    else $out.='<div class="poster-empty">پوستر موجود نیست</div>';
    $out.='</div><div class="detail-content"><a class="back-link" href="'.e(localUrl('/')).'">← بازگشت به ویترین</a><h1>'.e($name).'</h1>';
    if ($original!=='' && $original!==$name) $out.='<p class="original-name" dir="auto">'.e($original).'</p>';
    $out.='<div class="detail-chips">';
    if ($rating!=='') $out.='<span class="rating-chip"><span>IMDb</span><b>'.e($rating).'</b></span>';
    foreach(array_unique(array_filter([$year,$product,($sameCountry?'':$country),($age!==''?'رده سنی '.$age:''),$runtime,$note])) as $chip) $out.='<span class="detail-chip">'.e($chip).'</span>';
    $out.='</div>';
    if ($genre!=='') {
        $out.='<div class="genre-list">';
        foreach(array_filter(preg_split('/\s*[,،]\s*|\s+[-–]\s+/u',$genre)?:[]) as $g) $out.='<span>'.e(trim($g)).'</span>';
        $out.='</div>';
    }
    if ($director!=='' || $actors!=='') {
        $out.='<dl class="detail-meta">';
        if ($director!=='') $out.='<div><dt>کارگردان</dt><dd dir="auto">'.e($director).'</dd></div>';
        if ($actors!=='') {
            $names=array_filter(preg_split('/\s*[,،]\s*/u',$actors)?:[]);
            $out.='<div><dt>بازیگران</dt><dd class="cast-list" dir="auto">';
            foreach($names as $actor) $out.='<a href="'.e(localUrl('/search?q='.rawurlencode(trim($actor)))).'">'.e(trim($actor)).'</a>';
            $out.='</dd></div>';
        }
        $out.='</dl>';
    }
    if ($summary!=='') $out.='<div class="synopsis"><h2>خلاصه داستان</h2><p>'.e($summary).'</p></div>';
    $out.='<div class="hero-cta"><a class="watch-cta" href="#versions">نسخه‌های پخش <span>↓</span></a>';
    
    $out.='</div></div></section><section id="versions" class="detail-section"><div class="section-heading"><div><h2>نسخه‌های پخش</h2><p>کیفیت موردنظر را انتخاب کنید.</p></div>';
    if ($entries) $out.='<span class="section-count">'.count($entries).' نسخه</span>';
    $out.='</div>';
    if ($media['partial']) $out.='<p class="notice">در پاسخ اولیه فقط فصل قابل مشاهدهٔ سایت استخراج شده است. فصل‌های دیگر ممکن است پس از انتخاب در سایت مبدأ بارگذاری شوند.</p>';
    if (!$entries) {
        $out.='<div class="empty">لینک رسمی پخش در HTML دریافتی وجود ندارد. ممکن است سایت پس از انتخاب فصل یا با درخواست جداگانه آن را بارگذاری کند.</div>';
    } else {
        $groups=[];
        foreach($media['seasonOrder'] as $seasonLabel) $groups[$seasonLabel]=[];
        foreach($entries as $entry) $groups[$entry['season']][]=$entry;
        $groups=array_filter($groups);
        $i=0;
        foreach($groups as $season=>$group) {
            if ($season!=='') $out.='<details class="season-group"'.($i===0?' open':'').'><summary><span>'.e($season).'</span><small>'.count($group).' نسخه</small></summary><div class="media-list">';
            else $out.='<div class="media-list">';
            $episodes=[];
            foreach($group as $entry) {
                $episode='';
                if ($season!=='' && preg_match('/^\s*قسمت\s*([0-9۰-۹٠-٩]+)\s*[-–—:：]?\s*(.*)$/u',$entry['name'],$m)) {
                    $episode='قسمت '.$m[1];
                    if (trim($m[2])!=='') $entry['display']=trim($m[2]);
                }
                $episodes[$episode][]=$entry;
            }
            foreach($episodes as $episode=>$versions) {
                if ($episode!=='') $out.='<div class="episode-group"><div class="episode-heading"><strong>'.e($episode).'</strong><small>'.count($versions).' کیفیت</small></div><div class="media-list">';
                foreach($versions as $entry) $out.=detailActions($entry,$route);
                if ($episode!=='') $out.='</div></div>';
            }
            $out.='</div>'.($season!==''?'</details>':'');
            $i++;
        }
    }
    $out.='</section>';
    $out.=relatedDetailShelf($x,$root,$route,'actors');
    $commentForm=$x->query('.//form[@action="acts/api" or @action="/acts/api"][.//textarea[@name="des_comment"]]',$root)->item(0);
    if ($commentForm) $out.='<section class="detail-section"><h2>ثبت نظر</h2><form class="comment-form" method="post" action="'.e(localUrl($route)).'"><input type="hidden" name="_csrf" value="'.e($_SESSION['csrf']).'"><textarea name="des_comment" maxlength="1600" required placeholder="نظر شما درباره این اثر"></textarea><button name="_send_comment" value="1">ارسال نظر با حساب جاری</button></form></section>';
    if ($comments) {
        $out.='<section class="detail-section comments"><div class="section-heading"><h2>نظرات</h2><span class="section-count">'.count($comments).' نظر خوانده‌شده</span></div><div class="comment-list">';
        foreach($comments as $i=>$comment) {
            if ($i===4) $out.='</div><details class="more-comments"><summary>نمایش '.(count($comments)-4).' نظر دیگر</summary><div class="comment-list">';
            $out.='<article class="comment-card"><div class="comment-avatar" aria-hidden="true">●</div><div class="comment-main"><div class="comment-head"><strong>'.e($comment['name']).'</strong><time>'.e($comment['date']).'</time></div><p>'.e($comment['body']).'</p></div></article>';
        }
        $out.='</div>'.(count($comments)>4?'</details>':'').'</section>';
    }
    return $out.relatedDetailShelf($x,$root,$route,'related').'</article>';
}

if (scalar($_POST['_ajax']??'')==='media') {handleMediaAjax();exit;}

$configMobile = getenv('FILMJU_MOBILE') ?: MOBILE;
$configPassword = getenv('FILMJU_PASSWORD') ?: PASSWORD;
$configured = $configMobile!=='' && $configPassword!=='';
$error=''; $active=false; $captcha=''; $content=''; $locked=null; $route='/'; $title='ویترین'; $redirectTo=null; $isDetail=false;
try {
    $route=remoteRoute(scalar($_POST['r'] ?? $_GET['r'] ?? '/')) ?? throw new RuntimeException('این مسیر در برنامه پشتیبانی نمی‌شود.');
    $route=mergeQuery($route,cleanFormData($_GET));
    $isPost=($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST';
    if ($isPost && !hash_equals($_SESSION['csrf'],scalar($_POST['_csrf']??''))) throw new RuntimeException('درخواست معتبر نیست. صفحه را تازه کنید.');
    if ($isPost && in_array(pathOf($route),['/filters','/filters.php'],true) && isset($_POST['submit_filter'])) {
        header('Location: '.localUrl(filterRoute($_POST)),true,303); exit;
    }
    $dir=privateDirectory();
    $jar=$dir.DIRECTORY_SEPARATOR.'account.cookies';
    $pending=$dir.DIRECTORY_SEPARATOR.'challenge-'.$_SESSION['pending_key'].'.cookies';
    $lockPath=$dir.DIRECTORY_SEPARATOR.'account.lock';
    $autoMarker=$dir.DIRECTORY_SEPARATOR.'auto-login-attempted';
    if (is_link($lockPath)) throw new RuntimeException('مسیر قفل نشست نامعتبر است.');
    $locked=fopen($lockPath,'c');
    if (!$locked || !flock($locked,LOCK_EX)) throw new RuntimeException('قفل نشست در دسترس نیست.');
    // Discard abandoned login-challenge files; never clear the account jar here.
    foreach (glob($dir.DIRECTORY_SEPARATOR.'challenge-*.cookies') ?: [] as $old) {
        if ($old!==$pending && !is_link($old) && is_file($old) && filemtime($old)<time()-172800) @unlink($old);
    }
    // Every browser checks the same server-side account cookie jar.
    $home=requestRemote('/',$jar);
    $active=isAuthenticated($home);
    // Migrate a still-valid cookie jar from the preceding index.php version,
    // when opened in the same browser session. Never guess a prior jar.
    $legacyKey=scalar($_SESSION['key']??'');
    if (!$active && preg_match('/^[a-f0-9]{64}$/D',$legacyKey)) {
        $legacy=sys_get_temp_dir().DIRECTORY_SEPARATOR.'filmju-'.$legacyKey.'.cookies';
        if (is_file($legacy) && !is_link($legacy)) {
            try {
                $oldHome=requestRemote('/',$legacy);
                if (isAuthenticated($oldHome)) {
                    if (!copy($legacy,$jar)) throw new RuntimeException('انتقال نشست قبلی ممکن نشد.');
                    @chmod($jar,0600);
                    $home=$oldHome;
                    $active=true;
                }
                unset($_SESSION['key']);
            } catch (Throwable $ignored) {
                // A failed migration must not block the regular login flow.
            }
        }
    }
    $autoLogin=false;
    if ($active) {
        unset($_SESSION['captcha'],$_SESSION['manual_captcha']);
        if (is_file($pending)) @unlink($pending);
        if (is_file($autoMarker)) @unlink($autoMarker);
    } elseif ($configured && CAPTCHA_RESPONSE!=='' && !$isPost && empty($_SESSION['manual_captcha'])) {
        // One automatic attempt per invalid server-side session, not per browser.
        // A rejection requires user intervention, not retries on every refresh.
        if (!file_exists($autoMarker) && !is_link($autoMarker)) {
            $mark=@fopen($autoMarker,'x');
            if ($mark!==false) {
                fclose($mark);
                @chmod($autoMarker,0600);
                $autoLogin=true;
            }
        } else {
            $_SESSION['manual_captcha']=true;
        }
    }
    if (!$active && ($autoLogin || ($isPost && isset($_POST['_login'])))) {
        $manual=CAPTCHA_RESPONSE==='' || !empty($_SESSION['manual_captcha']);
        $mobile=$configured?$configMobile:trim(scalar($_POST['mobile']??''));
        $password=$configured?$configPassword:scalar($_POST['password']??'');
        $answer=$manual?trim(scalar($_POST['captcha']??'')):CAPTCHA_RESPONSE;
        if ($mobile==='' || $password==='' || $answer==='') throw new RuntimeException('اطلاعات ورود یا پاسخ سوال کامل نیست.');
        if ($manual && (empty($_SESSION['captcha']) || !is_file($pending))) {
            throw new RuntimeException('سوال امنیتی منقضی شده است. صفحه را تازه کنید.');
        }
        // Establish the challenge/session just as the provider's login form does.
        // The configured response is never assumed successful: verify the session.
        if (!$manual && ($autoLogin || empty($_SESSION['captcha']) || !is_file($pending))) {
            $_SESSION['captcha']=newChallenge($pending);
        }
        unset($_SESSION['captcha']);
        // Until successful authentication, require a new manual challenge on retry.
        $_SESSION['manual_captcha']=true;
        requestRemote('/login',$pending,['mobile'=>$mobile,'password'=>$password,'captcha'=>$answer,'submit'=>'']);
        $verified=requestRemote('/',$pending);
        if (isAuthenticated($verified)) {
            ensureJar($jar);
            if (!copy($pending,$jar)) throw new RuntimeException('ذخیره نشست تأییدشده امکان‌پذیر نبود.');
            @chmod($jar,0600);
            @unlink($pending);
            if (is_file($autoMarker)) @unlink($autoMarker);
            unset($_SESSION['manual_captcha'],$_SESSION['captcha']);
            $active=true;
            $home=$verified;
            $redirectTo=localUrl($route);
        } else {
            $error='ورود تأیید نشد. اطلاعات ورود و پاسخ سوال جدید را بررسی کنید.';
        }
    }
    if ($active && $redirectTo===null) {
        if ($isPost && isset($_POST['_send_comment'])) {
            $params=[];parse_str(parse_url($route,PHP_URL_QUERY)??'', $params);
            $id=scalar($params['m']??'');$body=trim(scalar($_POST['des_comment']??''));
            if (!in_array(pathOf($route),['/movie','/movie.php'],true)||!ctype_digit($id)||$body===''||textLength($body)>1600) throw new RuntimeException('نظر یا شناسه اثر معتبر نیست.');
            requestRemote('/acts/api',$jar,['video_id'=>$id,'des_comment'=>$body,'sub_send_comment'=>'ارسال']);
            $_SESSION['comment_notice']='درخواست ثبت نظر ارسال شد؛ نمایش آن به پاسخ و تأیید سایت اصلی بستگی دارد.';
            $redirectTo=localUrl($route);
        }
        $queryPost=$isPost && !isset($_POST['_login']) && !isset($_POST['_newcaptcha']);
        $post=$queryPost && in_array(pathOf($route),QUERY_POST_PATHS,true)?cleanFormData($_POST):null;
        $response=$route==='/' && $post===null?$home:requestRemote($route,$jar,$post);
        if (isLoginPage($response)) {
            $active=false;
            $error='نشست سایت اصلی منقضی شده است. برای ادامه دوباره تأیید کنید.';
        } else {
            $isDetail=in_array(pathOf($response['route']),['/movie','/movie.php'],true);
            $movieTitle=null;
            if ($isDetail) $content=renderMovieDetail($response['body'],$response['route'],$movieTitle);
            else $content=renderCatalog($response['body'],$response['route']);
            $title=match(pathOf($route)) {
                '/movie','/movie.php'=>$movieTitle??'جزئیات فیلم یا سریال',
                '/search','/search.php'=>'جستجو',
                '/list','/list.php'=>'فهرست فیلم و سریال',
                '/filters','/filters.php'=>'جستجوی پیشرفته',
                '/s-earchcast','/s-earchcast.php'=>'بازیگران',
                '/faves','/faves.php'=>'نشان‌ها',
                default=>'ویترین'
            };
        }
    }
    if (!$active) {
        if (isset($_POST['_newcaptcha'])) $_SESSION['manual_captcha']=true;
        if (isset($_POST['_newcaptcha']) || empty($_SESSION['captcha']) || !is_file($pending)) $_SESSION['captcha']=newChallenge($pending);
        $captcha=scalar($_SESSION['captcha']);
    }
} catch (Throwable $ex) {
    // No raw cURL headers, account credentials or internal paths in the UI.
    $error=$ex instanceof RuntimeException?$ex->getMessage():'پردازش صفحه ناموفق بود.';
    if (!$active && !empty($_SESSION['captcha'])) $captcha=scalar($_SESSION['captcha']);
} finally {
    if (is_resource($locked)) {flock($locked,LOCK_UN); fclose($locked);}
}
if ($redirectTo!==null && $error==='') {
    header('Location: '.$redirectTo,true,303);
    exit;
}
$showCaptcha=CAPTCHA_RESPONSE==='' || !empty($_SESSION['manual_captcha']);
$csrf=scalar($_SESSION['csrf']);
$q=[]; parse_str(parse_url($route,PHP_URL_QUERY)??'', $q);
$searchText=pathOf($route)==='/search' || pathOf($route)==='/search.php'?scalar($q['q']??''):'';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=e($title)?> | فری فیلم</title>
<style>
:root{color-scheme:dark;--bg:#101116;--panel:#1a1c24;--border:#30333e;--text:#f0f1f3;--muted:#9ba0ae;--gold:#f2ce7c}
*{box-sizing:border-box}html{min-height:100%;scroll-behavior:smooth}body{margin:0;background:var(--bg);color:var(--text);font:14px/1.75 Tahoma,Arial,sans-serif}a{color:inherit;text-decoration:none}a:hover{color:var(--gold)}button,input,select,textarea{font:inherit;border:1px solid var(--border);border-radius:10px;background:#23252e;color:#fff;padding:10px 13px;max-width:100%}button,input[type=submit]{cursor:pointer;border:0;background:var(--gold);color:#17140c;font-weight:bold}input[type=checkbox],input[type=radio]{accent-color:var(--gold)}button:hover,input[type=submit]:hover{filter:brightness(1.08)}img{display:block;max-width:100%;height:auto;border-radius:7px}main{max-width:1450px;margin:auto;padding:26px 28px 56px}.sitehead{border-bottom:1px solid var(--border);background:#15161d}.headwrap{max-width:1450px;margin:auto;padding:18px 28px;display:flex;align-items:center;gap:24px;flex-wrap:wrap}.brand{font-size:24px;font-weight:900;letter-spacing:2px;color:var(--gold);white-space:nowrap}.nav{display:flex;align-items:center;flex-wrap:wrap;gap:6px}.nav a{padding:7px 11px;color:#d1d3dc;border-radius:7px;white-space:nowrap}.nav a:hover,.nav .current{background:#27262b;color:var(--gold)}.searchbar{display:flex;align-items:center;gap:8px;margin-inline-start:auto}.searchbar input:not([type=hidden]){width:220px}.status{display:inline-block;color:#84d2a0;font-size:12px;white-space:nowrap}.topline{display:flex;align-items:center;gap:15px;margin-bottom:14px}.topline h1{font-size:25px;margin:0;line-height:1.4}.topline a{color:var(--muted);border:1px solid var(--border);border-radius:8px;padding:5px 12px;margin-inline-start:auto}.error{background:#38262b;border:1px solid #70424a;border-radius:12px;padding:14px 18px;margin-bottom:20px;color:#ffcbcb}.login{width:min(420px,100%);margin:45px auto;background:var(--panel);border:1px solid var(--border);border-radius:20px;padding:27px}.login h1{margin:0 0 18px;font-size:22px}.login label{display:block;margin:12px 0}.login input:not([type=hidden]){display:block;width:100%;margin-top:6px}.login button{width:100%;margin-top:14px}.login small{display:block;color:var(--muted);margin-top:14px;font-size:12px}.login img{border-radius:5px;margin:6px 0;background:#fff;width:auto;max-width:100%}.login .secondary{background:transparent;color:var(--muted);border:1px solid var(--border);font-weight:normal}.shelf{margin:24px 0 40px}.vitrin_head_rows{display:flex;align-items:center;gap:12px;margin:0 0 16px}.vitrin_title_rows{font-size:20px;font-weight:bold}.vitrin_line_main{flex:1}.vitrin_line_main hr{border:0;border-top:1px solid var(--border)}.vitrin_btn_load_more{color:var(--gold);font-size:13px;padding:6px;white-space:nowrap}.scrolly{display:grid;grid-template-columns:repeat(auto-fill,minmax(148px,1fr));gap:15px}.scrolly_actor_Height{display:grid;grid-auto-flow:column;grid-auto-columns:125px;grid-template-columns:none;overflow-x:auto;padding-bottom:10px;scroll-snap-type:x proximity}.scrolly_actor_Height .movie_item{scroll-snap-align:start}.movie_item{position:relative;background:var(--panel);border:1px solid var(--border);border-radius:13px;overflow:hidden;min-width:0;transition:transform .18s,border-color .18s}.movie_item:hover{transform:translateY(-3px);border-color:#86754e}.movie_item>a{display:flex;height:100%;flex-direction:column;color:var(--text)}.movie_item_img{width:100%;aspect-ratio:2/3;object-fit:cover;border-radius:0;background:#292b35}.movie_item_title{display:block;padding:12px;font-size:13px;font-weight:bold;overflow-wrap:anywhere}.movie_item_year,.movie_item_imdb{position:absolute;top:8px;font-size:12px;background:#15151be6;padding:2px 7px;border-radius:6px}.movie_item_year{right:8px}.movie_item_imdb{left:8px;color:var(--gold)}.actor_item_Height{border-radius:12px;text-align:center}.actor_item_imgHeight{aspect-ratio:1/1;object-fit:cover}.actor_act{color:var(--muted);font-size:12px;padding:0 0 9px}.catalog .movie_item:not(.scrolly .movie_item){display:inline-block;vertical-align:top;width:clamp(140px,18vw,185px);margin:7px}.catalog form:not(.searchbar){display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:12px 0 20px;padding:14px;border:1px solid var(--border);background:var(--panel);border-radius:12px}.catalog label{display:inline-block;margin:5px}.catalog p{max-width:95ch}.catalog table{border-collapse:collapse;max-width:100%;width:100%;background:var(--panel);margin-block:10px}.catalog th,.catalog td{border:1px solid var(--border);padding:10px;word-break:break-word}.catalog img:not(.movie_item_img){max-height:450px;object-fit:contain}.catalog h2,.catalog h3{color:var(--gold);margin-top:20px}.catalog .pagination{display:flex;gap:10px;flex-wrap:wrap}.catalog .page-link{display:inline-block;border:1px solid var(--border);padding:7px 10px;border-radius:8px}.catalog details{padding:12px;background:var(--panel);border-radius:8px}.empty{color:var(--muted);padding:25px;border:1px dashed var(--border);border-radius:12px}.login .inline-error{margin-top:12px;color:#ffb6b6}
@media(max-width:750px){main{padding:16px 12px 35px}.headwrap{padding:14px 12px;gap:8px}.brand{font-size:21px}.nav{width:100%;order:3;overflow:auto;flex-wrap:nowrap}.nav a{padding:6px 8px}.searchbar{width:100%;order:4;margin:3px 0}.searchbar input:not([type=hidden]){flex:1;width:100%;min-width:0}.scrolly{grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px}.scrolly_actor_Height{grid-template-columns:none;grid-auto-columns:105px}.vitrin_title_rows{font-size:15px}.topline h1{font-size:20px}.catalog .movie_item:not(.scrolly .movie_item){width:calc(50% - 14px)}}
/* Dedicated movie detail UI: the source page's layout is not reused. */
:root{--detail-bg:#12151c;--detail-card:#191e28;--detail-border:#2a313e;--detail-accent:#f3cd78;--detail-muted:#a4adbf}
.detail-shell{max-width:1260px;margin:0 auto;padding:10px 0 30px}
.detail-hero{display:grid;grid-template-columns:minmax(190px,245px) minmax(0,1fr);align-items:start;gap:34px;padding:30px;background:radial-gradient(ellipse at 95% 0%,#2b2831 0%,transparent 50%),#181c25;border:1px solid var(--detail-border);border-radius:24px;overflow:hidden;box-shadow:0 16px 48px #0003}
.detail-poster{aspect-ratio:2/3;background:#10131a;border-radius:15px;overflow:hidden;box-shadow:0 13px 35px #0005;border:1px solid #ffffff12}
.catalog .detail-poster img{display:block;width:100%;height:100%;max-height:none;aspect-ratio:2/3;object-fit:cover;border-radius:0}
.poster-empty{height:100%;display:grid;place-items:center;color:var(--detail-muted)}
.detail-content{min-width:0;padding-top:2px}
.back-link{display:inline-block;font-size:12px;color:var(--detail-muted);margin-bottom:12px}
.detail-content h1{font-size:clamp(23px,3vw,38px);line-height:1.45;margin:0 0 4px;font-weight:800;letter-spacing:-.5px;overflow-wrap:anywhere}
.detail-content .original-name{font-size:16px;color:var(--detail-muted);margin:0 0 14px;text-align:right;direction:ltr;max-width:none}
.detail-chips,.genre-list{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:13px 0}
.detail-chip,.rating-chip,.genre-list span{border:1px solid #353d4e;padding:5px 11px;border-radius:8px;font-size:12px;color:#ccd4e3;background:#1d2532}
.rating-chip{display:inline-flex;align-items:center;gap:9px;color:#15130e;background:var(--detail-accent);border-color:transparent;direction:ltr;font-weight:bold}
.rating-chip b{font-size:15px}
.genre-list span{background:transparent;border-color:#424653;color:#e1e4eb}
.detail-meta{display:grid;gap:10px;margin:15px 0 10px}
.detail-meta>div{display:grid;grid-template-columns:75px minmax(0,1fr);gap:12px;align-items:baseline;padding-top:10px;border-top:1px solid #ffffff12}
.detail-meta dt{color:var(--detail-muted);font-size:12px}
.detail-meta dd{margin:0;line-height:1.9;font-size:14px;text-align:right;overflow-wrap:anywhere}
.cast-list{display:flex;flex-wrap:wrap;gap:6px 14px;justify-content:flex-end}
.cast-list a{color:#e4e8f0;border-bottom:1px dashed #738098}
.cast-list a:hover{color:var(--detail-accent)}
.synopsis{padding-top:10px;margin-top:9px;border-top:1px solid #ffffff12}
.catalog .detail-content .synopsis h2{font-size:15px;color:#fff;margin:0 0 5px}
.detail-content .synopsis p{color:#c7cbd4;line-height:2;max-width:100%;margin:0;overflow-wrap:anywhere}
.hero-cta{display:flex;align-items:center;flex-wrap:wrap;gap:14px;margin-top:22px}
.watch-cta{font-weight:bold;color:#17140d;background:var(--detail-accent);padding:10px 17px;border-radius:10px;display:inline-flex;align-items:center;gap:22px}
.watch-cta:hover{color:#17140d;filter:brightness(1.07)}
.muted{color:var(--detail-muted);font-size:12px}
.detail-section{margin-top:32px;scroll-margin-top:18px}
.section-heading{display:flex;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px}
.catalog .section-heading h2{margin:0;font-size:23px;color:#f4f5f8}
.section-heading p{margin:3px 0 0;color:var(--detail-muted);font-size:13px}
.section-count{font-size:12px;white-space:nowrap;color:var(--detail-muted);background:#1b2330;border:1px solid var(--detail-border);border-radius:9px;padding:5px 10px}
.media-list{display:grid;gap:10px}
.media-card{display:flex;gap:20px;align-items:center;justify-content:space-between;background:#181d27;border:1px solid var(--detail-border);border-radius:14px;padding:15px 18px}
.media-info{display:flex;align-items:flex-start;flex-direction:column;gap:5px;min-width:0}
.media-type{display:flex;align-items:center;gap:9px;font-size:14px;color:#f5f6f8;overflow-wrap:anywhere}
.media-dot{width:8px;height:8px;border-radius:50%;background:#82c9aa;flex:none}
.media-size{font-size:12px;color:var(--detail-muted);margin-right:17px}
.media-actions{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px;flex:0 1 470px}
.media-action{display:flex;align-items:center;justify-content:center;gap:6px;padding:10px 11px;border-radius:9px;white-space:nowrap;min-height:42px;font-size:12px;font-weight:700;color:#f8fafc;border:1px solid transparent;cursor:pointer}
.vlc-btn{background:#d88729;color:#211605}.direct-btn{background:#15803d;border-color:#22c55e;color:#fff}.browser-btn{background:#315bce}
.media-action:disabled{opacity:.55;cursor:wait}.media-action:hover{filter:brightness(1.13)}
.catalog .season-group{background:#151a23;border:1px solid var(--detail-border);border-radius:14px;margin-bottom:12px;padding:0;overflow:hidden}
.season-group summary{display:flex;align-items:center;gap:12px;padding:15px 18px;color:#e9edf4;font-weight:bold;cursor:pointer;list-style:none;background:#1d2635}
.season-group summary::-webkit-details-marker{display:none}
.season-group summary::after{content:'⌄';font-size:21px;line-height:1;margin-right:auto;color:#dce3ef;transition:transform .2s}
.season-group[open] summary::after{transform:rotate(180deg)}
.season-group summary small{color:var(--detail-muted);font-weight:normal;font-size:12px}
.season-group>.media-list{padding:12px}.episode-group{background:#141923;border:1px solid #2b3544;border-radius:13px;overflow:hidden}.episode-heading{display:flex;align-items:center;justify-content:space-between;padding:11px 15px;background:#222b3a;color:#f0f2f6}.episode-heading small{color:var(--detail-muted);font-size:11px;font-weight:normal}.episode-group>.media-list{padding:8px}.episode-group .media-card{background:#1b222e}
.notice{background:#252b36;border:1px solid #434c60;color:#d8deeb;padding:12px 15px;border-radius:12px;font-size:13px;max-width:none!important}
.comment-list{display:grid;gap:9px}
.comment-card{background:#171d27;border:1px solid #2a3445;padding:15px 17px;border-radius:13px;display:flex;align-items:flex-start;gap:13px}
.comment-avatar{flex:none;width:34px;height:34px;display:grid;place-items:center;background:#2f3e51;border-radius:50%;color:#92a3b7;font-size:13px}
.comment-main{flex:1;min-width:0}
.comment-head{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
.comment-head strong{color:#e9eaf1;font-size:13px;overflow-wrap:anywhere}
.comment-head time{color:#99a4b8;font-size:11px;direction:ltr}
.comment-main p{color:#c9cfdc;line-height:1.95;margin:5px 0 0;max-width:none;overflow-wrap:anywhere}
.catalog .more-comments{background:transparent;padding:0;margin-top:10px}
.more-comments summary{color:var(--detail-accent);cursor:pointer;padding:10px 0}
dialog.media-dialog{width:min(720px,calc(100% - 32px));max-height:90vh;overflow:auto;padding:0;border:1px solid #394356;border-radius:18px;background:#191f2b;color:#f1f4f8;box-shadow:0 24px 90px #0009}
dialog.media-dialog::backdrop{background:#000b;backdrop-filter:blur(4px)}
.dialog-head{padding:20px 22px;border-bottom:1px solid #344053;display:flex;gap:15px;align-items:flex-start;justify-content:space-between}
.dialog-head h2{font-size:19px;margin:0;color:#fff}
.dialog-head p{font-size:12px;margin:4px 0 0;color:var(--detail-muted)}
.dialog-close{background:#2d3646!important;color:#fff!important;border:0!important;border-radius:50%;width:35px;height:35px;display:grid;place-items:center;font-size:21px;line-height:1;padding:0;flex:none}
.dialog-body{padding:20px 22px}
.dialog-state{display:flex;align-items:center;gap:8px;color:#cbd3e3;padding:10px 0;line-height:1.8}
.dialog-state.error-state{color:#ffb8af}
.dialog-error{color:#ffb8af}
.dialog-video{width:100%;height:auto;max-height:53vh;background:#000;border-radius:10px;display:block;margin:0 0 13px}
.dialog-links{display:flex;flex-direction:column;gap:11px}
.dialog-links input{direction:ltr;text-align:left;width:100%;overflow:auto;font-size:12px;border-color:#424c60;border-radius:9px;padding:12px;background:#10151e}
.dialog-actions{display:flex;flex-wrap:wrap;gap:9px}
.dialog-actions a,.dialog-actions button{font-size:12px;background:#34435a;color:#fff;padding:10px 14px;border-radius:9px;border:0;font-weight:700;cursor:pointer}
.dialog-actions .vlc-open{background:#d88729;color:#22140a}.dialog-actions .open-direct{background:#365fcf}
.dialog-label{color:var(--detail-muted);font-size:12px;margin:0}
.dialog-tip{color:var(--detail-muted);font-size:12px;line-height:1.9;margin:8px 0 0}
[hidden]{display:none!important}
@media(max-width:850px){.detail-hero{gap:20px;padding:20px;grid-template-columns:minmax(130px,190px) minmax(0,1fr)}.media-card{align-items:stretch;flex-direction:column;gap:11px}.media-actions{flex:auto}.detail-section{margin-top:25px}}
@media(max-width:540px){.detail-shell{padding-top:0}.detail-hero{display:flex;flex-direction:column;padding:17px;gap:20px;border-radius:17px}.detail-poster{width:min(175px,60%);align-self:center}.detail-content{width:100%}.detail-content h1{font-size:24px}.detail-meta>div{grid-template-columns:65px minmax(0,1fr)}.media-actions{gap:5px}.media-action{white-space:normal;line-height:1.5;padding:9px 4px;font-size:11px}.media-card{padding:12px}.season-group>.media-list{padding:8px}.dialog-body,.dialog-head{padding:15px}.catalog .section-heading h2{font-size:19px}.comment-card{padding:11px;gap:8px}.comment-avatar{width:27px;height:27px}}


.filter-panel{display:grid!important;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;padding:24px;background:#191d27;border:1px solid #343b48;border-radius:18px}.filter-field{min-width:0;border:0;padding:0;margin:0}.filter-field legend{padding:0 0 10px;font-weight:700}.filter-field.wide,.filter-footer{grid-column:1/-1}.filter-field select,.filter-field input:not([type=checkbox]){width:100%;max-width:none!important}.choice-grid{display:flex;flex-wrap:wrap;gap:8px}.choice{display:inline-flex!important;position:relative;cursor:pointer;margin:0!important}.choice input{position:absolute;opacity:0;width:1px!important}.choice span{display:block;border:1px solid #404958;background:#222a37;border-radius:9px;padding:8px 13px}.choice input:checked+span{background:#d9b66c;color:#171717;border-color:#d9b66c}.choice input:focus-visible+span{outline:2px solid white}.filter-footer,.page-nav,.page-nav form{display:flex!important;flex-wrap:wrap;gap:10px;align-items:center}.page-nav{justify-content:center;margin:24px 0}.page-nav a,.catalog a:has(>.item_pop_genre){display:inline-flex;padding:8px 13px;border:1px solid #414958;border-radius:9px;margin:3px}.page-nav .selected{background:#e6c16e;color:#171717}.page-nav input{width:95px!important}.comment-form{display:grid!important;gap:12px}.comment-form textarea{width:100%;min-height:110px}.comment-form button{justify-self:start}.notice{padding:12px;border:1px solid #455c51;border-radius:10px}.catalog a:has(>.item_pop_genre){background:#222a37}.catalog .item_pop_genre{display:inline-block}@media(max-width:650px){.filter-panel{grid-template-columns:1fr 1fr;padding:14px}}

.catalog .page-nav{display:flex!important;justify-content:center;align-items:center;gap:8px;flex-wrap:wrap;margin:28px auto}.catalog .page-nav a,.catalog .page-nav button,.catalog .page-nav input{height:42px;min-width:42px;box-sizing:border-box;margin:0!important;padding:0 12px!important;display:inline-flex;align-items:center;justify-content:center;border-radius:9px;line-height:1.2}.catalog .page-nav form{display:flex!important;align-items:center;gap:8px;margin:0!important;padding:0!important;background:transparent!important;border:0!important;box-shadow:none!important;width:auto!important}.catalog .page-nav label{display:flex!important;align-items:center;gap:8px;margin:0!important}.catalog .page-nav input{width:82px!important;text-align:center}.fave-empty{text-align:center;padding:64px 18px;background:#191d27;border:1px solid #343b48;border-radius:18px}.fave-symbol{font-size:64px;color:#e6c16e;line-height:1}.fave-empty h2{margin:18px 0 8px}.fave-empty p{color:#aab3c4;margin:0 auto 22px}.fave-empty a{display:inline-flex;padding:10px 18px;margin:5px;border:1px solid #485365;border-radius:9px}.fave-empty a:first-child{background:#e6c16e;color:#171717}
.catalog .fave-tabs{display:flex;gap:10px;margin:0 0 20px;align-items:center}.catalog .fave-tabs a{display:inline-flex;align-items:center;justify-content:center;min-width:100px;padding:8px 16px;background:#222a37;border:1px solid #404958;border-radius:9px}.catalog .fave-tabs a.selected{background:#e6c16e;color:#171717;border-color:#e6c16e}.catalog .page-nav form{flex:0 0 auto!important;min-width:0!important}.catalog .page-nav label{white-space:nowrap}.catalog .page-nav input,.catalog .page-nav button,.catalog .page-nav a{height:42px!important;min-height:42px!important;max-height:42px!important}
.catalog .content-tabs{flex-wrap:wrap}.catalog .content-tabs a{min-width:85px}
</style>
</head>
<body>
<header class="sitehead"><div class="headwrap">
<a class="brand" href="<?=e(localUrl('/'))?>">فری فیلم</a>
<?php if($active): ?>
<nav class="nav" aria-label="منوی اصلی">
<?php foreach(['/' => 'ویترین','/list?t=movie&d=A'=>'سینمایی','/list?t=serie&d=A'=>'سریال','/filters'=>'فیلترها','/s-earchcast?t=list'=>'بازیگران','/faves?t=movie'=>'نشان‌ها','/?changelng=t'=>'تغییر زبان عنوان‌ها'] as $link=>$label): ?>
<a class="<?=pathOf($route)===pathOf($link) && $route===$link?'current':''?>" href="<?=e(localUrl($link))?>"><?=e($label)?></a>
<?php endforeach; ?>
</nav>
<form class="searchbar" method="get" action=""><input type="hidden" name="r" value="/search"><input name="q" value="<?=e($searchText)?>" placeholder="جستجوی فیلم و سریال" aria-label="جستجو" required><button type="submit">جستجو</button></form>
<span class="status">● متصل</span>
<?php endif; ?>
</div></header>
<main>
<?php if(!empty($_SESSION['comment_notice'])): ?><div class="notice"><?=e($_SESSION['comment_notice'])?></div><?php unset($_SESSION['comment_notice']); endif; ?>
<?php if($error!==''): ?><div class="error" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if(!$active): ?>
<div class="login">
<h1>ورود به حساب</h1>
<?php if($captcha!==''): ?>
<form method="post" action="<?=e(localUrl($route))?>">
<input type="hidden" name="_csrf" value="<?=e($csrf)?>">
<?php if(!$configured): ?>
<label>شماره موبایل<input name="mobile" type="tel" required autocomplete="username"></label>
<label>رمز عبور<input name="password" type="password" required autocomplete="current-password"></label>
<?php else: ?>
<small>اطلاعات ورود در تنظیمات سرور قرار دارد.</small>
<?php endif; ?>
<?php if($showCaptcha): ?>
<label>حاصل جمع اعداد
<img src="<?=e($captcha)?>" alt="سوال امنیتی">
<input name="captcha" required inputmode="numeric" autocomplete="off" autofocus></label>
<?php endif; ?>
<button name="_login" value="1">ورود و ادامه</button>
</form>
<form method="post" action="<?=e(localUrl($route))?>"><input type="hidden" name="_csrf" value="<?=e($csrf)?>"><button class="secondary" name="_newcaptcha" value="1">ورود با سوال امنیتی</button></form>
<?php else: ?>
<a href="<?=e(localUrl($route))?>">تلاش مجدد</a>
<?php endif; ?>
<small>نشست حساب روی سرور نگهداری می‌شود و بین مرورگر عادی و خصوصی مشترک است. اگر ورود با پاسخ تنظیم‌شده پذیرفته نشود، سوال امنیتی جدید نمایش داده می‌شود.</small>
</div>
<?php else: ?>
<?php if(!$isDetail): ?><div class="topline"><h1><?=e($title)?></h1><a href="<?=e(localUrl($route))?>">به‌روزرسانی</a></div><?php endif; ?>
<div class="catalog">
<?php if (trim(strip_tags($content))!=='' || str_contains($content,'<img')): ?>
    <?= $content ?>
<?php else: ?>
    <div class="empty">محتوای قابل نمایش در پاسخ سایت یافت نشد. اگر این صفحه با JavaScript بارگذاری می‌شود، برای پشتیبانی از آن به ساختار درخواست آن نیاز است.</div>
<?php endif; ?>
</div>
<?php endif; ?>
</main>
<?php if($active && $isDetail): ?>
<dialog class="media-dialog" id="media-dialog" aria-labelledby="media-dialog-title" dir="rtl">
    <div class="dialog-head">
        <div><h2 id="media-dialog-title">پخش و دریافت لینک</h2><p id="media-dialog-version"></p></div>
        <button class="dialog-close" type="button" id="media-close" aria-label="بستن">×</button>
    </div>
    <div class="dialog-body">
        <p class="dialog-state" id="media-state" role="status">در حال دریافت لینک...</p>
        <video class="dialog-video" id="media-video" controls playsinline preload="metadata" hidden></video>
        <div class="dialog-links" id="media-links" hidden>
            <p class="dialog-label" id="media-expiry"></p>
            <label class="dialog-label" for="media-url">آدرس مستقیم</label>
            <input id="media-url" type="text" readonly dir="ltr" autocomplete="off" spellcheck="false">
            <div class="dialog-actions">
                <a class="vlc-open" id="media-vlc" href="#" hidden>باز کردن VLC</a>
                <a class="open-direct" id="media-direct" href="#" target="_blank" rel="noopener noreferrer">باز کردن لینک مستقیم</a>
                <button type="button" id="media-copy">کپی لینک</button>
                <button type="button" id="media-play-browser">پخش در مرورگر</button>
            </div>
            <p class="dialog-tip" id="media-tip"></p>
        </div>
    </div>
</dialog>
<script nonce="<?=e($scriptNonce)?>">
(() => {
 'use strict';
 const $ = id => document.getElementById(id);
 const dialog=$('media-dialog'), video=$('media-video'), state=$('media-state'), links=$('media-links');
 const urlInput=$('media-url'), vlc=$('media-vlc'), direct=$('media-direct'), tip=$('media-tip');
 const titles={vlc:'پخش با VLC',direct:'لینک مستقیم',browser:'پخش در مرورگر'};
 const csrf=<?=json_encode($csrf,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
 let data=null, requestId=0, busyButton=null, controller=null;
 const showState=(message,error=false)=>{state.textContent=message;state.classList.toggle('error-state',error);state.hidden=false;};
 function stopVideo(){video.pause();video.removeAttribute('src');video.load();video.hidden=true;}
 function clearDialog(){
   requestId++;
   if(controller){controller.abort();controller=null;}
   if(busyButton){busyButton.disabled=false;busyButton=null;}
   stopVideo();data=null;links.hidden=true;urlInput.value='';direct.removeAttribute('href');vlc.removeAttribute('href');vlc.hidden=true;
 }
 function showDialog(){if(!dialog.open){if(typeof dialog.showModal==='function')dialog.showModal();else dialog.setAttribute('open','');}}
 function closeDialog(){if(dialog.open&&typeof dialog.close==='function')dialog.close();else{dialog.removeAttribute('open');clearDialog();}}
 $('media-close').addEventListener('click',closeDialog);
 dialog.addEventListener('close',clearDialog);
 dialog.addEventListener('click',e=>{if(e.target===dialog)closeDialog();});
 function playBrowser(){
   if(!data)return;
   video.hidden=false;
   video.src=data.url;
   video.load();
   showState('در حال آماده‌سازی ویدیو...');
   video.play().catch(()=>{if(!video.error)showState('برای شروع پخش، دکمه Play ویدیو را بزنید.');});
   tip.textContent='پخش مستقیم به فرمت و کدک قابل پشتیبانی مرورگر و اجازه میزبان بستگی دارد. اگر ویدیو باز نشد، با VLC پخش کنید.';
 }
 video.addEventListener('loadedmetadata',()=>{if(!video.hidden)showState('ویدیو آماده پخش است.');});
 video.addEventListener('playing',()=>{if(!video.hidden)state.hidden=true;});
 video.addEventListener('error',()=>{if(!video.hidden&&data)showState('مرورگر نتوانست این فایل را پخش کند. لینک مستقیم یا VLC را امتحان کنید.',true);});
 $('media-play-browser').addEventListener('click',playBrowser);
 $('media-copy').addEventListener('click',async()=>{
   if(!data)return;
   try{await navigator.clipboard.writeText(data.url);showState('لینک کپی شد.');}
   catch{urlInput.select();showState('برای کپی لینک Ctrl+C را بزنید.');}
 });
 document.addEventListener('click',async e=>{
   const button=e.target.closest('.media-action');
   if(!button)return;
   e.preventDefault();
   clearDialog();
   const mode=button.dataset.mode,id=++requestId;
   const newTab=mode==='direct'?window.open('about:blank','_blank'):null;
   if(newTab)newTab.opener=null;
   controller=new AbortController();
   button.disabled=true;busyButton=button;
   $('media-dialog-title').textContent=titles[mode]||'پخش و دریافت لینک';
   $('media-dialog-version').textContent=button.dataset.label||'';
   tip.textContent='';
   direct.hidden=false;
   showState('در حال دریافت لینک معتبر از سایت...');
   showDialog();
   try{
     const form=new URLSearchParams({_ajax:'media',_csrf:csrf,ticket:button.dataset.ticket});
     const r=await fetch(location.pathname,{method:'POST',credentials:'same-origin',cache:'no-store',body:form,signal:controller.signal});
     let response;
     try{ response=await r.json(); }catch{throw Error('پاسخ سرور PHP قابل خواندن نیست (HTTP '+r.status+'). صفحه را تازه کنید.');}
     if(id!==requestId){if(newTab&&!newTab.closed)newTab.close();return;}
     if(!response.ok || !response.media)throw Error(response.error||'دریافت لینک ناموفق بود.');
     data=response.media;
     urlInput.value=data.url;direct.href=data.url;
     vlc.hidden=!data.vlc;if(data.vlc)vlc.href=data.vlc;
     $('media-expiry').textContent=data.expires?'اعتبار لینک تا '+new Date(data.expires*1000).toLocaleString('fa-IR'):'زمان انقضا از طرف سایت اعلام نشده است.';
     links.hidden=false;
     showState('لینک دریافت شد.');
     if(mode==='direct'){if(newTab&&!newTab.closed){newTab.location.replace(data.url);closeDialog();}else{showState('مرورگر تب جدید را مسدود کرد؛ لینک مستقیم را باز کنید.');}}
     else if(mode==='browser')playBrowser();
     else if(mode==='vlc'){
       tip.textContent='اگر برنامه VLC باز نشد، آدرس مستقیم را کپی کنید و در VLC از Media > Open Network Stream استفاده کنید.';
       if(data.vlc){
         showState('لینک آماده است؛ اگر VLC باز نشد، «باز کردن VLC» را بزنید.');
         if(navigator.userActivation?.isActive){try{vlc.click();}catch{}}
       }
       else showState('پروتکل رسمی VLC ارائه نشد؛ آدرس مستقیم را در VLC باز کنید.');
     } else {
       tip.textContent='این آدرس به‌صورت موقت از پاسخ سایت دریافت شده است.';
     }
   }catch(err){
     if(newTab&&!newTab.closed)newTab.close();
     if(id===requestId && err.name!=='AbortError')showState(err.message||'خطای ارتباط هنگام دریافت لینک.',true);
   }finally{
     if(id===requestId){button.disabled=false;busyButton=null;controller=null;}
   }
 });
})();
</script>
<?php endif; ?>
</body></html>
