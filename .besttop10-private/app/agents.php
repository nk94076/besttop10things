<?php
declare(strict_types=1);
// Site agents (Admin › Agents). They run from the hourly cron (scripts/content-advisor.php), each once a day
// at its own hour, and write what they did to agent_log:
//  - seo: the Content Advisor autopilot (quality rewrites, keywords, internal links, SEO fixes)
//  - posts: new articles from keyword ideas (part of the autopilot, weekly)
//  - crawl: visits every page like a search engine; finds errors, slow pages, missing titles/descriptions,
//    broken links and images; fixes broken internal links and missing images by itself
//  - index: asks Search Console which pages Google has indexed, re-submits new/changed pages (IndexNow) and
//    adds internal links to pages Google is ignoring

db()->exec('CREATE TABLE IF NOT EXISTS agent_log (id INTEGER PRIMARY KEY, agent TEXT NOT NULL, day TEXT NOT NULL, ok INTEGER NOT NULL DEFAULT 1, message TEXT NOT NULL DEFAULT "", url TEXT NOT NULL DEFAULT "", created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS crawl_issues (url TEXT NOT NULL, type TEXT NOT NULL, detail TEXT NOT NULL DEFAULT "", seen_at TEXT NOT NULL, PRIMARY KEY(url,type));
CREATE TABLE IF NOT EXISTS index_status (url TEXT PRIMARY KEY, verdict TEXT NOT NULL DEFAULT "", coverage TEXT NOT NULL DEFAULT "", last_crawl TEXT NOT NULL DEFAULT "", checked_at TEXT NOT NULL)');

const AGENTS=['seo'=>['SEO agent','Rewrites weak articles, fixes keywords, titles, descriptions, FAQs and internal links.',10],
 'posts'=>['Posts agent','Writes new articles each week from the best keyword ideas.',10],
 'crawl'=>['Crawl & bug agent','Checks every page for errors, slow loading, missing titles, broken links and images — and fixes what it can.',3],
 'index'=>['Indexing agent','Checks which pages Google has indexed, re-submits new and changed pages, and links up pages Google ignores.',4]];

// Where the crawler fetches pages (AGENT_BASE is only for local testing).
function agentBase(): string { return rtrim((string)(getenv('AGENT_BASE')?:siteBase()),'/'); }
// Full autopilot by default (once): SEO + posts agents on, 10 fixes a day, 3 new articles a week published when they
// score 75+. Anything changed later in the admin is kept.
if(setting('autopilot_defaults_v1')===''){foreach(['autopilot_on'=>'1','autopilot_hour'=>'10','autopilot_posts'=>'10','autopilot_new_week'=>'3','autopilot_new_publish'=>'1','autopilot_defaults_v1'=>'1'] as $k=>$v)run('INSERT OR IGNORE INTO settings(key,value) VALUES (?,?)',[$k,$v]);}
function agentLog(string $agent, bool $ok, string $msg, string $url=''): void {
 run('INSERT INTO agent_log(agent,day,ok,message,url,created_at) VALUES (?,?,?,?,?,?)',[$agent,date('Y-m-d'),$ok?1:0,mb_substr($msg,0,1000),mb_substr($url,0,500),date('c')]);
}
function agentOn(string $a): bool { return setting("agent_{$a}_on",'1')==='1'; }
function agentHour(string $a): int { return (int)setting("agent_{$a}_hour",(string)AGENTS[$a][2]); }
function agentDue(string $a): bool { return agentOn($a)&&setting("agent_{$a}_last")!==date('Y-m-d')&&(int)date('G')>=agentHour($a); }
function agentMark(string $a): void { run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',["agent_{$a}_last",date('Y-m-d')]); }

// Internal paths that always exist (static routes of index.php).
const STATIC_PATHS=['/','/reviews','/top-10','/categories','/compare','/about','/how-we-review','/privacy','/contact','/terms','/sitemap.xml','/robots.txt','/feed.xml','/llms.txt','/llms-full.txt','/ads.txt'];
function internalPathExists(string $path): bool {
 $path=rtrim((string)parse_url($path,PHP_URL_PATH),'/')?:'/';
 if(in_array($path,STATIC_PATHS,true)||str_starts_with($path,'/assets/')||str_starts_with($path,'/uploads/')||str_starts_with($path,'/files/')||str_starts_with($path,'/go/'))return true;
 if(preg_match('~^/category/([a-z0-9-]+)$~',$path,$m))return (bool)query('SELECT 1 FROM categories WHERE slug=?',[$m[1]]);
 if(preg_match('~^/author/([a-z0-9-]+)$~',$path,$m))return (bool)query('SELECT 1 FROM authors WHERE slug=?',[$m[1]]);
 if(preg_match('~^/([a-z0-9-]+)$~',$path,$m))return (bool)query('SELECT 1 FROM reviews r WHERE r.slug=? AND '.live(),[$m[1]]);
 return false;
}

// ---- Crawl & bug agent ----
function crawlUrls(): array {
 $u=array_map(fn($p)=>agentBase().$p,['/','/reviews','/top-10','/categories','/compare','/about','/how-we-review','/privacy','/contact','/terms']);
 foreach(query('SELECT slug FROM categories') as $c)$u[]=agentBase().'/category/'.$c['slug'];
 foreach(query('SELECT slug FROM reviews r WHERE '.live()) as $r)$u[]=agentBase().'/'.$r['slug'];
 return $u;
}
// Fetches many URLs in parallel. Returns url => [code, seconds, body].
function fetchMany(array $urls, bool $head=false, int $parallel=6): array {
 $out=[];$mh=curl_multi_init();$queue=$urls;$active=[];
 $add=function()use(&$queue,&$active,$mh,$head){$u=array_shift($queue);if($u===null)return;$ch=curl_init($u);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>$head,CURLOPT_MAXREDIRS=>5,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_NOBODY=>$head,CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; BestTop10SiteAgent/1.0)',CURLOPT_HTTPHEADER=>['Accept: text/html,*/*']]);
  curl_multi_add_handle($mh,$ch);$active[(int)$ch]=[$ch,$u];};
 for($i=0;$i<$parallel;$i++)$add();
 while($active){
  curl_multi_exec($mh,$running);curl_multi_select($mh,1.0);
  while($info=curl_multi_info_read($mh)){$ch=$info['handle'];[, $u]=$active[(int)$ch];
   $out[$u]=[(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),(float)curl_getinfo($ch,CURLINFO_TOTAL_TIME),$head?'':(string)curl_multi_getcontent($ch),curl_error($ch)];
   curl_multi_remove_handle($mh,$ch);curl_close($ch);unset($active[(int)$ch]);$add();}
 }
 curl_multi_close($mh);
 return $out;
}
// Repairs internal links in article text: renamed posts get their new URL, links to pages that no longer
// exist become plain text. Missing featured images fall back to the default. Returns a list of fixes.
function fixInternalLinks(): array {
 $fixes=[];
 foreach(query("SELECT * FROM reviews WHERE status!='trash'") as $p){
  $body=$p['body'];$changed=[];
  $body=preg_replace_callback('~\[([^\]]+)\]\((/[^)\s]*)\)~u',function($m)use(&$changed){
   if(internalPathExists($m[2]))return $m[0];
   $to=redirectFor(rtrim((string)parse_url($m[2],PHP_URL_PATH),'/'));
   if($to&&internalPathExists($to)){$changed[]="{$m[2]} → $to";return '['.$m[1].']('.$to.')';}
   $changed[]="removed dead link {$m[2]}";return $m[1];
  },$body);
  if($changed){saveRevision($p,'Before crawl agent link fixes');run('UPDATE reviews SET body=?,updated_at=? WHERE id=?',[$body,date('c'),$p['id']]);$fixes[]=['/'.$p['slug'],'“'.$p['title'].'”: '.implode('; ',$changed)];}
  $img=(string)$p['image'];
  if((str_starts_with($img,'/uploads/')||str_starts_with($img,'/assets/'))&&!is_file(dirname((string)realpath(ROOT)).'/www.besttop10things.com'.$img)){
   run('UPDATE reviews SET image=? WHERE id=?',['/assets/hero.jpg',$p['id']]);$fixes[]=['/'.$p['slug'],'“'.$p['title'].'”: featured image '.$img.' was missing, replaced with the default image'];
  }
 }
 return $fixes;
}
function runCrawlAgent(): array {
 agentMark('crawl');@set_time_limit(0);
 $out=[];
 foreach(fixInternalLinks() as [$u,$m]){agentLog('crawl',true,'Fixed: '.$m,$u);$out[]="Fixed: $m";}
 $issues=[];$titles=[];
 $pages=fetchMany(crawlUrls());
 foreach($pages as $u=>[$code,$sec,$html,$err]){
  $path=(string)parse_url($u,PHP_URL_PATH)?:'/';
  if($code===0){$issues[]=[$path,'down','Could not load: '.$err];continue;}
  if($code>=400){$issues[]=[$path,'error',"HTTP $code"];continue;}
  if($sec>3)$issues[]=[$path,'slow','Took '.round($sec,1).'s to load (aim for under 2s)'];
  $t=preg_match('~<title>(.*?)</title>~is',$html,$m)?trim(html_entity_decode(strip_tags($m[1]))):'';
  if($t==='')$issues[]=[$path,'title','No page title'];else $titles[$t][]=$path;
  if(!preg_match('~<meta name="description" content="([^"]{20,})"~i',$html))$issues[]=[$path,'description','No meta description'];
  if(preg_match('~<meta name="robots" content="[^"]*noindex~i',$html)&&!str_contains($path,'?'))$issues[]=[$path,'noindex','Page tells Google not to index it'];
  preg_match_all('~<img[^>]+src="(/[^"]+)"~i',$html,$im);
  foreach(array_unique($im[1]) as $src){$f=dirname((string)realpath(ROOT)).'/www.besttop10things.com'.parse_url($src,PHP_URL_PATH);if(!is_file($f))$issues[]=[$path,'image','Missing image '.$src];}
 }
 foreach($titles as $t=>$ps)if(count($ps)>1)foreach($ps as $p)$issues[]=[$p,'duplicate-title','Same title as '.(count($ps)-1).' other page(s): “'.mb_strimwidth($t,0,60,'…').'”'];
 // Site files search engines and AdSense read.
 foreach(['/robots.txt'=>'Sitemap:','/sitemap.xml'=>'<urlset','/ads.txt'=>'pub-'] as $p=>$needle){$r=fetchMany([agentBase().$p])[agentBase().$p]??[0,0,'',''];if($r[0]!==200||!str_contains($r[2],$needle))$issues[]=[$p,'site-file',"$p is missing or wrong (HTTP {$r[0]})"];}
 // Outbound and affiliate links, checked once a week (at most 80 per run).
 if(time()-strtotime(setting('crawl_links_last')?:'2000-01-01')>6*86400){
  run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['crawl_links_last',date('c')]);
  $ext=[];foreach(query("SELECT slug,body,cta_url FROM reviews r WHERE ".live()) as $r){preg_match_all('~\]\((https?://[^)\s]+)\)~',$r['body'],$lm);foreach(array_merge($lm[1],$r['cta_url']?[$r['cta_url']]:[]) as $l)$ext[$l]??='/'.$r['slug'];}
  foreach(fetchMany(array_slice(array_keys($ext),0,80),true) as $l=>[$code]){if($code===404||$code===410||$code===0)$issues[]=[$ext[$l],'broken-link',"Outbound link is broken ($code): ".mb_strimwidth($l,0,120,'…')];}
  run("DELETE FROM crawl_issues WHERE type='broken-link'");
 }
 run("DELETE FROM crawl_issues WHERE type!='broken-link'");
 foreach($issues as [$p,$type,$d])run('INSERT OR REPLACE INTO crawl_issues(url,type,detail,seen_at) VALUES (?,?,?,?)',[$p,$type,$d,date('c')]);
 $bad=count(array_filter($issues,fn($i)=>in_array($i[1],['down','error','site-file','broken-link','image'],true)));
 $msg='Checked '.count($pages).' pages: '.($issues?count($issues).' problem(s) found ('.$bad.' serious)':'no problems found').'.';
 agentLog('crawl',$bad===0,$msg);$out[]=$msg;
 return $out;
}

// ---- Indexing agent ----
function gscInspect(string $url): array {
 if($mock=getenv('GSC_MOCK_DIR')){$d=json_decode((string)@file_get_contents($mock.'/inspect.json'),true)?:[];return $d[$url]??['verdict'=>'NEUTRAL','coverageState'=>'Discovered - currently not indexed'];}
 $r=gscHttp('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',[CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.gscToken(),'Content-Type: application/json'],
  CURLOPT_POSTFIELDS=>json_encode(['inspectionUrl'=>$url,'siteUrl'=>setting('gsc_property')])]);
 return $r['inspectionResult']['indexStatusResult']??[];
}
function runIndexAgent(): array {
 agentMark('index');@set_time_limit(0);$out=[];
 // 1) Tell Bing / IndexNow about everything new or changed since the last run.
 $since=setting('index_pinged_at')?:date('c',strtotime('-2 days'));
 $changed=array_map(fn($r)=>'/'.$r['slug'],query('SELECT slug FROM reviews r WHERE '.live().' AND (r.updated_at>? OR r.published_at>?)',[$since,$since]));
 $ok=!$changed||indexNowPing(array_merge($changed,['/','/sitemap.xml']));
 if($ok)run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['index_pinged_at',date('c')]);
 if($changed){agentLog('index',$ok,'Submitted '.count($changed).' new or updated page(s) to IndexNow (Bing, Yandex, ChatGPT search)'.($ok?'.':' — IndexNow did not confirm, will retry tomorrow.'));$out[]='IndexNow: '.count($changed);}
 // 2) Ask Google, through Search Console, about up to 40 pages a day (oldest check first).
 if(!gscKey()||setting('gsc_property')===''){agentLog('index',false,'Search Console is not connected, so Google indexing cannot be checked. Connect it in Admin › Search Console.');return $out;}
 $known=[];foreach(query('SELECT url,checked_at FROM index_status') as $r)$known[$r['url']]=$r['checked_at'];
 $urls=crawlUrls();usort($urls,fn($a,$b)=>strcmp($known[$a]??'',$known[$b]??''));
 $checked=0;$notIndexed=[];
 foreach(array_slice($urls,0,40) as $u){
  try{$s=gscInspect($u);}catch(Throwable $e){agentLog('index',false,'Search Console: '.$e->getMessage());break;}
  $checked++;
  run('INSERT OR REPLACE INTO index_status(url,verdict,coverage,last_crawl,checked_at) VALUES (?,?,?,?,?)',[$u,(string)($s['verdict']??''),(string)($s['coverageState']??''),(string)($s['lastCrawlTime']??''),date('c')]);
  if(($s['verdict']??'')!=='PASS')$notIndexed[]=$u;
 }
 // 3) Help pages Google has not indexed: add links to them from related articles (once a month each).
 $helped=0;
 foreach($notIndexed as $u){
  if($helped>=3||!aiAvailable())break;
  $slug=trim((string)parse_url($u,PHP_URL_PATH),'/');$p=query('SELECT id,title FROM reviews r WHERE slug=? AND '.live(),[$slug])[0]??null;if(!$p)continue;
  $k='index_helped_'.$p['id'];if(time()-strtotime(setting($k)?:'2000-01-01')<30*86400)continue;
  run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',[$k,date('c')]);
  try{$m=linkOrphan((int)$p['id']);agentLog('index',true,'Not indexed yet, so added internal links: '.$m,'/'.$slug);$helped++;}catch(Throwable $e){agentLog('index',false,'“'.$p['title'].'”: '.$e->getMessage(),'/'.$slug);}
 }
 if($notIndexed)indexNowPing(array_map(fn($u)=>(string)parse_url($u,PHP_URL_PATH),$notIndexed));
 $tot=query("SELECT COUNT(*) n,SUM(verdict='PASS') ok FROM index_status")[0];
 $msg="Checked $checked page(s) in Google. Indexed so far: ".(int)$tot['ok'].' of '.(int)$tot['n'].' checked pages.'.($notIndexed?' Not indexed yet: '.count($notIndexed).'.':'');
 agentLog('index',true,$msg);$out[]=$msg;
 return $out;
}

// Called by the hourly cron.
function runDueAgents(): array {
 $out=[];
 foreach(['crawl'=>'runCrawlAgent','index'=>'runIndexAgent'] as $a=>$fn)if(agentDue($a)){try{$out=array_merge($out,$fn());}catch(Throwable $e){agentLog($a,false,'Stopped with an error: '.$e->getMessage());$out[]="$a failed: ".$e->getMessage();}}
 return $out;
}
