<?php
declare(strict_types=1);
// Content Advisor: keyword ideas, a per-post "content doctor", AI-generated fixes and drafts.
// Nothing here publishes or rewrites an article on its own: fixes are applied by an editor (with undo),
// drafts stay drafts. The only optional automatic change is SEO title/description for low-CTR pages.

const STOPWORDS = ['a','an','the','and','or','for','to','of','in','on','with','your','you','how','what','is','are','best','vs','do','does','can','my','i','it','at','by','from','this','that','which','why','when'];

// Words that say nothing about a topic ("best review", "top guide", the site's own name): such searches are not
// worth an article of their own.
const GENERIC_WORDS=['best','top','review','reviews','reviewed','guide','guides','buying','things','thing','products','product','website','websites','site','sites','list','lists','ten','compare','comparison','vs','good','great','new','latest','online','free','cheap','buy','besttop10things','besttop10'];
function isTopicKeyword(string $kw): bool {
 $k=mb_strtolower($kw);if(str_contains(str_replace(' ','',$k),'besttop10'))return false;
 return (bool)array_diff(kwTokens($k),GENERIC_WORDS,array_map('mb_strtolower',kwTokens(setting('site_name'))));
}
function kwTokens(string $s): array {
 $w=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($s),-1,PREG_SPLIT_NO_EMPTY);
 return array_values(array_unique(array_filter($w,fn($t)=>mb_strlen($t)>2&&!in_array($t,STOPWORDS,true))));
}

// ---- Keyword ideas -------------------------------------------------------

// Google's public autocomplete (what people actually type). Cached per seed for 7 days.
function suggestKeywords(string $seed): array {
 $ck='suggest_cache_'.md5($seed);$c=json_decode(setting($ck),true);
 if(is_array($c)&&time()-($c['t']??0)<7*86400)return $c['s'];
 if($mock=getenv('SUGGEST_MOCK_DIR')){$s=json_decode((string)@file_get_contents($mock.'/'.preg_replace('/[^a-z0-9]+/','-',mb_strtolower($seed)).'.json'),true)?:[];}
 else{
  $ch=curl_init('https://suggestqueries.google.com/complete/search?client=firefox&hl=en&q='.rawurlencode($seed));
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>6,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_USERAGENT=>'Mozilla/5.0']);
  $raw=(string)curl_exec($ch);curl_close($ch);
  $j=json_decode(mb_convert_encoding($raw,'UTF-8','UTF-8, ISO-8859-1'),true);$s=is_array($j[1]??null)?array_values(array_filter($j[1],'is_string')):[];
  usleep(250000);
 }
 run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',[$ck,json_encode(['t'=>time(),'s'=>$s])]);
 return $s;
}

// Which live post (if any) already targets a keyword.
function coveringPost(string $kw): ?array {
 static $posts=null;
 $posts??=query("SELECT r.id,r.slug,r.title,lower(r.focus_keyword) AS fk FROM reviews r WHERE r.status!='trash'");
 $k=mb_strtolower(trim($kw));$t=kwTokens($k);
 foreach($posts as $p)if($p['fk']!==''&&($p['fk']===$k||str_contains($k,$p['fk'])&&mb_strlen($p['fk'])>=mb_strlen($k)*0.7))return $p;
 if(count($t)>=2)foreach($posts as $p){$tt=kwTokens($p['title'].' '.$p['fk']);if(!array_diff($t,$tt))return $p;}
 return null;
}

// Category whose posts share the most words with the keyword.
function guessCategory(string $kw): int {
 static $docs=null;
 $docs??=array_map(fn($r)=>[(int)$r['category_id'],kwTokens($r['t'])],query("SELECT category_id,title||' '||focus_keyword||' '||c.name AS t FROM reviews r JOIN categories c ON c.id=r.category_id WHERE ".live()));
 $score=[];$t=kwTokens($kw);foreach($docs as [$c,$w])$score[$c]=($score[$c]??0)+count(array_intersect($t,$w));
 arsort($score);return (int)(array_key_first($score)??(query('SELECT id FROM categories ORDER BY id LIMIT 1')[0]['id']??0));
}

// "Easy win" score 0–100: long-tail, question-shaped, already showing in Google, and not covered yet.
function ideaScore(string $kw, int $impr, float $pos): int {
 $words=count(preg_split('/\s+/',trim($kw)));$s=30;
 $s+=min(25,max(0,$words-2)*8);
 if(preg_match('/^(how|what|which|why|when|is|are|can|do|does|should|best)\b/i',$kw)||str_contains($kw,' vs '))$s+=10;
 if($impr>0){$s+=min(25,(int)(log10($impr+1)*10));if($pos>=8&&$pos<=40)$s+=10;}
 return max(0,min(100,$s));
}

// Rebuild the idea list from category names, focus keywords and (if connected) Search Console.
function refreshKeywordIdeas(int $maxSeeds=30): int {
 $seeds=[];
 foreach(categories() as $c)if((int)$c['total']>0){foreach(['best '.$c['name'],'how to choose '.$c['name'],$c['name'].' tips',$c['name'].' for beginners'] as $s)$seeds[]=[$s,(int)$c['id']];}
 foreach(query("SELECT focus_keyword,category_id FROM reviews r WHERE ".live()." AND focus_keyword!='' ORDER BY published_at DESC LIMIT 20") as $r){$seeds[]=[$r['focus_keyword'],(int)$r['category_id']];$seeds[]=['best '.$r['focus_keyword'],(int)$r['category_id']];}
 $seeds=array_slice($seeds,0,$maxSeeds);$n=0;
 $gsc=[];if(gscKey()&&setting('gsc_property')!==''){try{foreach(gscQuery(['query'],date('Y-m-d',strtotime('-30 days')),date('Y-m-d',strtotime('-2 days')),1000) as $r)$gsc[mb_strtolower($r['keys'][0])]=$r;}catch(Throwable){}}
 $add=function(string $kw,int $cat,string $src)use(&$n,$gsc){
  $kw=trim(preg_replace('/\s+/',' ',mb_strtolower($kw)));if(mb_strlen($kw)<6||mb_strlen($kw)>90||!isTopicKeyword($kw))return;
  $g=$gsc[$kw]??null;$cov=coveringPost($kw);
  run('INSERT INTO keyword_ideas(keyword,category_id,source,impressions,position,score,status,post_id,created_at) VALUES (?,?,?,?,?,?,?,?,?)
   ON CONFLICT(keyword) DO UPDATE SET impressions=excluded.impressions,position=excluded.position,score=excluded.score,post_id=coalesce(keyword_ideas.post_id,excluded.post_id),status=CASE WHEN excluded.post_id IS NOT NULL AND keyword_ideas.status="new" THEN "covered" ELSE keyword_ideas.status END',
   [$kw,$cat,$src,(int)($g['impressions']??0),(float)($g['position']??0),$cov?0:ideaScore($kw,(int)($g['impressions']??0),(float)($g['position']??0)),$cov?'covered':'new',$cov['id']??null,date('c')]);
  $n++;
 };
 foreach($seeds as [$seed,$cat])foreach(suggestKeywords($seed) as $s)$add($s,$cat,'google');
 // Searches Google already shows the site for, but beyond page 1: the quickest wins for a new article.
 foreach($gsc as $k=>$r)if($r['position']>10&&$r['impressions']>=2)$add($k,guessCategory($k),'search console');
 run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['ideas_refreshed',date('c')]);
 return $n;
}

// ---- Content doctor ------------------------------------------------------

// Issues for every live post, worst first. Each issue: [severity 1–3, code, title, detail].
function diagnosePosts(): array {
 $posts=query('SELECT r.*,c.name AS category FROM reviews r JOIN categories c ON c.id=r.category_id WHERE '.live().' ORDER BY r.published_at DESC');
 $bodies=implode("\n",array_column($posts,'body'));
 $byPage=[];$byQuery=[];$gscOn=false;
 if(gscKey()&&setting('gsc_property')!==''){try{
  foreach(gscQuery(['query','page'],date('Y-m-d',strtotime('-30 days')),date('Y-m-d',strtotime('-2 days')),5000) as $r){
   $p=postForUrl($r['keys'][1]);if(!$p)continue;$byPage[$p['id']][]=$r;$byQuery[mb_strtolower($r['keys'][0])][$p['id']]=$r;
  }$gscOn=true;}catch(Throwable){}}
 // Same keyword only competes within the same language.
 $lang=[];$fk=[];foreach($posts as $p){$lang[$p['id']]=detectLang($p['title'].' '.$p['body']);if(trim($p['focus_keyword'])!=='')$fk[mb_strtolower(trim($p['focus_keyword'])).'|'.$lang[$p['id']]][]=(int)$p['id'];}
 // In-article links pointing at each post: written links plus the automatic keyword links.
 $inbound=[];foreach($posts as $p){preg_match_all('~(?:\]\(|href=")/([a-z0-9-]+)~',$p['body'].autoLinks(e($p['body']),(int)$p['id'],(int)$p['category_id']),$lm);foreach(array_unique($lm[1]) as $sl)if($sl!==$p['slug'])$inbound[$sl]=($inbound[$sl]??0)+1;}
 $site=[];$invisible=0;$eligible=0;
 $out=[];
 foreach($posts as $p){
  $iss=[];$id=(int)$p['id'];$age=(time()-strtotime((string)($p['published_at']??$p['created_at'])))/86400;
  [$seo,$ai]=seoAnalyse($p);$s1=seoScore($seo);$s2=seoScore($ai);
  if($s1<100||$s2<100)$iss[]=[$s1<70||$s2<70?3:2,'analyser',"SEO $s1/100 · AI $s2/100",implode('; ',array_map(fn($c)=>$c[1],array_filter(array_merge($seo,$ai),fn($c)=>$c[0]!=='pass')))];
  [$qs,$qwhy]=qualityReport($p);
  if($qs<75)$iss[]=[3,'quality',"Content quality $qs/100",'Not yet strong enough for Google AdSense approval and good rankings: '.implode('; ',$qwhy).'. Use “Rewrite for quality” to turn it into a detailed, specific guide.'];
  $wc=str_word_count(strip_tags($p['body']));
  if($wc<800&&$qs>=75)$iss[]=[2,'thin',"Short article ($wc words)",'Competing pages usually cover the topic in more depth. Add sections that answer related questions, with practical steps and examples.'];
  $upd=(time()-strtotime((string)$p['updated_at']))/86400;
  if($upd>180)$iss[]=[1,'stale','Not updated for '.round($upd).' days','Refresh facts, availability and the year in the title where relevant; Google favours recently maintained guides.'];
  if(empty($inbound[$p['slug']]))$iss[]=[1,'orphan','No in-article links point here','It is linked from its category hub and the “Related” sidebar, but no article mentions it in the text. Add a sentence with a link to it in 1–2 related articles.'];
  $kw=mb_strtolower(trim($p['focus_keyword']));
  $peers=$kw!==''?array_values(array_diff($fk[$kw.'|'.$lang[$id]]??[],[$id])):[];
  if($peers)$iss[]=[3,'cannibal','Same focus keyword as '.count($peers).' other post'.(count($peers)>1?'s':''),'Pages targeting "'.$kw.'" compete with each other in Google, so both rank lower. Merge this post into the stronger one (301 redirect), or give it a different focus keyword.',$peers];
  if($gscOn){
   $rows=$byPage[$id]??[];$impr=array_sum(array_column($rows,'impressions'));
   if($age>21)$eligible++;
   if(!$rows&&$age>21){$invisible++;$iss[]=[3,'invisible','No Google impressions in 30 days','Google is not showing this page at all. Check it in Search Console › URL Inspection (is it indexed?), add internal links to it, and make the focus keyword more specific (long-tail).'];}
   if($rows){
    $avg=array_sum(array_map(fn($r)=>$r['position']*$r['impressions'],$rows))/max(1,$impr);
    if($avg>10&&$avg<=30)$iss[]=[2,'page2','Ranking on page 2–3 (avg. position '.round($avg,1).')','Close to page 1: expand the sections that match the searches below, add FAQs and internal links.'];
    $missing=[];$text=mb_strtolower(strip_tags($p['body'].' '.$p['title']));
    foreach($rows as $r){$q=mb_strtolower($r['keys'][0]);$t=kwTokens($q);if($r['impressions']>=5&&$t&&count(array_filter($t,fn($w)=>str_contains($text,$w)))<count($t))$missing[]=$q;}
    if($missing)$iss[]=[2,'missing','Searches the article does not answer','Google shows this page for: '.implode(', ',array_slice($missing,0,6)).'. Add a section or FAQ that covers them.'];
    foreach($rows as $r)if($r['position']<=10&&$r['impressions']>=30&&$r['ctr']<expectedCtr($r['position'])*0.6){$iss[]=[2,'ctr','Low click-through for "'.$r['keys'][0].'"','Position '.round($r['position'],1).' but only '.round($r['ctr']*100,1).'% click. Rewrite the SEO title and description to be more specific and compelling.'];break;}
    foreach($rows as $r){$q=mb_strtolower($r['keys'][0]);if(count($byQuery[$q]??[])>1&&$r['impressions']>=10){$iss[]=[2,'cannibal-gsc','Competes with another page for "'.$q.'"','Google alternates between two of your pages for this search. Consolidate or differentiate them.'];break;}}
   }
  }
  usort($iss,fn($a,$b)=>$b[0]<=>$a[0]);
  $out[]=['post'=>$p,'issues'=>$iss,'priority'=>array_sum(array_column($iss,0)),'missing'=>$missing??[],'scores'=>[$s1,$s2],'quality'=>$qs];
  unset($missing);
 }
 // When most pages have no impressions it is a site-wide indexing problem: report it once, not per post.
 if($gscOn&&$eligible>=5&&$invisible>=$eligible*0.5){
  foreach($out as &$o){$o['issues']=array_values(array_filter($o['issues'],fn($i)=>$i[1]!=='invisible'));$o['priority']=array_sum(array_column($o['issues'],0));}unset($o);
  $site[]=['invisible',"$invisible of $eligible published posts have no Google impressions in the last 30 days",'This is normal for a young site: Google has not indexed most pages yet. Speed it up: (1) Search Console › Sitemaps: submit /sitemap.xml and check it reads “Success”; (2) Search Console › Pages: see “Why pages aren’t indexed”; (3) URL Inspection › Request indexing for your 10 best posts; (4) get a few links from other websites (guest posts, Pinterest, social profiles). Then give it 2–6 weeks.'];
 }
 $GLOBALS['advisorSite']=$site;
 usort($out,fn($a,$b)=>$b['priority']<=>$a['priority']);
 return $out;
}

// ---- AI: fixes for a post, and new drafts ---------------------------------

function fixesSchema(): array {
 $str=['type'=>'string'];
 return aiObject([
  'summary'=>$str,
  'meta_title'=>$str,'meta_description'=>$str,'tldr'=>$str,
  'new_sections'=>['type'=>'array','items'=>aiObject(['heading'=>$str,'markdown'=>$str])],
  'faq'=>['type'=>'array','items'=>aiObject(['q'=>$str,'a'=>$str])],
 ],'fixes');
}

function generateFixes(int $postId): array {
 $d=null;foreach(diagnosePosts() as $x)if((int)$x['post']['id']===$postId)$d=$x;
 if(!$d)throw new RuntimeException('Post not found or not published.');
 $p=$d['post'];
 $issues=implode("\n",array_map(fn($i)=>'- '.$i[2].': '.$i[3],$d['issues']))?:'- No major issues; improve depth and usefulness.';
 $prompt="Improve this article so it ranks better and answers searchers fully.\n\nTitle: {$p['title']}\nCategory: {$p['category']}\nFocus keyword: ".($p['focus_keyword']?:'(none)')."\nCurrent SEO title: ".($p['meta_title']?:$p['title'])."\nCurrent meta description: ".($p['meta_description']?:$p['excerpt'])."\n\nProblems found:\n$issues\n\n".
  ($d['missing']?"Searches Google shows it for that it does not answer: ".implode('; ',$d['missing'])."\n\n":'').
  "Return:\n- summary: 1–2 sentences explaining what you changed and why.\n- meta_title: 40–60 characters, includes the focus keyword, specific and click-worthy (no clickbait, no year unless the article is about that year).\n- meta_description: 130–155 characters, includes the focus keyword, states the benefit.\n- tldr: a 1–3 sentence direct answer to the main question (max 300 characters).\n- new_sections: 1–3 NEW sections (heading without ##, 120–250 words of Markdown each) that fill the gaps above — especially the unanswered searches. Do not repeat what the article already says.\n- faq: 2–4 new questions (ending in ?) with 1–3 sentence answers, not already in the article.\n\nARTICLE (Markdown):\n".mb_substr($p['body'],0,60000);
 $fix=aiJson($prompt,fixesSchema());
 run('INSERT INTO ai_suggestions(post_id,data,created_at) VALUES (?,?,?) ON CONFLICT(post_id) DO UPDATE SET data=excluded.data,created_at=excluded.created_at',[$postId,json_encode($fix,JSON_UNESCAPED_UNICODE),date('c')]);
 return $fix;
}

function saveRevision(array $p, string $note): void {
 run('INSERT INTO post_revisions(post_id,title,meta_title,meta_description,tldr,takeaways,body,note,created_at) VALUES (?,?,?,?,?,?,?,?,?)',
  [$p['id'],$p['title'],$p['meta_title'],$p['meta_description'],$p['tldr']??'',$p['takeaways']??'',$p['body'],$note,date('c')]);
}

// Apply the chosen parts of a suggestion. $parts: meta, tldr, sections (indexes), faq (indexes).
function applyFixes(int $postId, array $parts): string {
 $p=query('SELECT * FROM reviews WHERE id=?',[$postId])[0]??null;$fix=json_decode((string)(query('SELECT data FROM ai_suggestions WHERE post_id=?',[$postId])[0]['data']??''),true);
 if(!$p||!$fix)throw new RuntimeException('No suggestion to apply.');
 saveRevision($p,'Before AI fixes');
 $body=str_replace("\r",'',trim($p['body']));$done=[];
 $sections=array_values(array_intersect_key($fix['new_sections']??[],array_flip(array_map('intval',(array)($parts['sections']??[])))));
 if($sections){
  $block=implode("\n\n",array_map(fn($s)=>'## '.trim(ltrim($s['heading'],'# '))."\n".trim($s['markdown']),$sections));
  // before the FAQ or the closing section, else at the end
  if(preg_match('/^##\s+(faqs?|frequently asked questions|final|conclusion|fazit|bottom line|in summary|verdict)/imu',$body,$m,PREG_OFFSET_CAPTURE))$body=rtrim(substr($body,0,$m[0][1]))."\n\n$block\n\n".substr($body,$m[0][1]);
  else $body.="\n\n$block";
  $done[]=count($sections).' section'.(count($sections)>1?'s':'');
 }
 $faq=array_values(array_intersect_key($fix['faq']??[],array_flip(array_map('intval',(array)($parts['faq']??[])))));
 if($faq){
  $qa=implode("\n\n",array_map(fn($f)=>'**'.rtrim(trim($f['q']),'?').'?**'."\n".trim($f['a']),$faq));
  if(preg_match('/^##\s+(?:faqs?|frequently asked questions).*$/imu',$body,$fm,PREG_OFFSET_CAPTURE)){
   $start=$fm[0][1]+strlen($fm[0][0]);$next=preg_match('/^##\s/mu',$body,$nm,PREG_OFFSET_CAPTURE,$start)?$nm[0][1]:strlen($body);
   $body=rtrim(substr($body,0,$next))."\n\n$qa\n\n".ltrim(substr($body,$next));
  }elseif(preg_match('/^##\s+(final|conclusion|fazit|bottom line|in summary|verdict)/imu',$body,$cm,PREG_OFFSET_CAPTURE))$body=rtrim(substr($body,0,$cm[0][1]))."\n\n## Frequently Asked Questions\n\n$qa\n\n".substr($body,$cm[0][1]);
  else $body.="\n\n## Frequently Asked Questions\n\n$qa";
  $done[]=count($faq).' FAQ'.(count($faq)>1?'s':'');
 }
 $meta=[$p['meta_title'],$p['meta_description']];if(!empty($parts['meta'])){$meta=[mb_substr(trim($fix['meta_title']),0,200),mb_substr(trim($fix['meta_description']),0,500)];$done[]='SEO title & description';}
 $tldr=$p['tldr'];if(!empty($parts['tldr'])){$tldr=mb_substr(trim($fix['tldr']),0,700);$done[]='quick answer';}
 if(!$done)throw new RuntimeException('Select at least one change to apply.');
 run('UPDATE reviews SET body=?,meta_title=?,meta_description=?,tldr=?,updated_at=? WHERE id=?',[trim($body)."\n",$meta[0],$meta[1],$tldr,date('c'),$postId]);
 run('DELETE FROM ai_suggestions WHERE post_id=?',[$postId]);
 indexNowPing([reviewUrl($p)]);
 return 'Applied: '.implode(', ',$done).'.';
}

// "No in-article links point here": the fix lives in OTHER articles. Picks the 1–2 most related live posts
// (same language, same category first, shared title words), has the AI write one natural sentence with a link
// to the orphan, and inserts it at the end of the most fitting section. A revision is saved first (undo in History).
function linkOrphan(int $targetId, int $max=2): string {
 $t=query('SELECT * FROM reviews r WHERE r.id=? AND '.live(),[$targetId])[0]??null;
 if(!$t)throw new RuntimeException('Post not found or not published.');
 $url='/'.$t['slug'];$lang=detectLang($t['title'].' '.$t['body']);
 $words=kwTokens($t['title'].' '.$t['focus_keyword']);
 $cands=[];
 foreach(query('SELECT * FROM reviews r WHERE r.id!=? AND '.live(),[$targetId]) as $p){
  if(str_contains($p['body'],']('.$url.')')||str_contains($p['body'],'href="'.$url.'"')||detectLang($p['title'].' '.$p['body'])!==$lang)continue;
  $tw=kwTokens($p['title'].' '.$p['focus_keyword']);
  $cands[]=[($p['category_id']===$t['category_id']?3:0)+count(array_intersect($words,$tw)),$p];
 }
 usort($cands,fn($a,$b)=>$b[0]<=>$a[0]);
 if(!$cands)throw new RuntimeException('No other published article in the same language to link from.');
 $done=[];$errors=[];
 $picked=array_merge([$cands[0]],array_filter(array_slice($cands,1,$max-1),fn($c)=>$c[0]>0));
 foreach($picked as [,$p]){
  $body=str_replace("\r",'',trim($p['body']));
  preg_match_all('/^##\s+(.+)$/mu',$body,$hm);
  $heads=array_values(array_filter(array_map('trim',$hm[1]),fn($h)=>!preg_match('/^(faqs?|frequently asked|häufig|questions fréquentes)/iu',$h)));
  $prompt="You are adding ONE internal link to an existing article so readers discover a related article.\n\nExisting article: {$p['title']}\nIts sections:\n- ".implode("\n- ",$heads?:['(no sections)'])."\n\nArticle to link to: {$t['title']}\nIts URL: $url\nWhat it is about: ".mb_substr($t['tldr']?:$t['excerpt'],0,400).
   "\n\nReturn:\n- section: the exact heading from the list above where a mention fits most naturally (empty string if none fits).\n- sentence: 1–2 natural sentences in the existing article's language that add value for the reader and contain exactly one Markdown link [descriptive anchor text]($url). The anchor must describe the topic (not \"click here\"/\"this article\"). No other links, no headings.";
  try{$r=aiJson($prompt,aiObject(['section'=>['type'=>'string'],'sentence'=>['type'=>'string']],'orphanlink'),2000,'low');}
  catch(RuntimeException $e){$errors[]=$e->getMessage();continue;}
  $sentence=trim(preg_replace('/\[([^\]]+)\]\((?!'.preg_quote($url,'/').'\))[^)]*\)/u','$1',(string)($r['sentence']??'')));
  if(!str_contains($sentence,']('.$url.')'))$sentence.=' Related: ['.$t['title'].']('.$url.').';
  // End of the chosen section, else just before the FAQ/conclusion, else at the end.
  $pos=null;$sec=trim((string)($r['section']??''));
  if($sec!==''&&preg_match('/^##\s+'.preg_quote($sec,'/').'\s*$/mu',$body,$m,PREG_OFFSET_CAPTURE)){
   $start=$m[0][1]+strlen($m[0][0]);$pos=preg_match('/^##\s/mu',$body,$n,PREG_OFFSET_CAPTURE,$start)?$n[0][1]:strlen($body);
  }elseif(preg_match('/^##\s+(faqs?|frequently asked questions|final|conclusion|fazit|bottom line|in summary|verdict)/imu',$body,$m,PREG_OFFSET_CAPTURE))$pos=$m[0][1];
  $new=$pos===null?$body."\n\n".$sentence:rtrim(substr($body,0,$pos))."\n\n".$sentence."\n\n".ltrim(substr($body,$pos));
  saveRevision($p,'Before adding a link to “'.$t['title'].'”');
  run('UPDATE reviews SET body=?,updated_at=? WHERE id=?',[trim($new)."\n",date('c'),$p['id']]);
  indexNowPing([reviewUrl($p)]);
  $done[]='“'.$p['title'].'”';
 }
 if(!$done)throw new RuntimeException('Could not add links: '.implode(' — ',$errors));
 return 'Added a link to this post in '.implode(' and ',$done).'. Undo in History if needed.';
}

// "Same focus keyword as another post": instead of merging, give this post its own, more specific focus keyword
// (a long-tail variation that matches what the article is really about) and align the SEO title/description.
function fixCannibal(int $postId): string {
 $p=query('SELECT * FROM reviews r WHERE r.id=? AND '.live(),[$postId])[0]??null;
 if(!$p)throw new RuntimeException('Post not found or not published.');
 $kw=trim($p['focus_keyword']);
 $peers=query('SELECT title,focus_keyword FROM reviews r WHERE r.id!=? AND lower(trim(r.focus_keyword))=lower(?) AND '.live(),[$postId,$kw]);
 $taken=array_map(fn($r)=>mb_strtolower(trim($r['focus_keyword'])),query("SELECT focus_keyword FROM reviews WHERE id!=? AND status!='trash' AND trim(focus_keyword)!=''",[$postId]));
 $heads=preg_match_all('/^##\s+(.+)$/mu',$p['body'],$m)?array_slice($m[1],0,12):[];
 $prompt="Two or more articles on one website target the same focus keyword \"$kw\", so they compete in Google. Give THIS article its own focus keyword.\n\nThis article: {$p['title']}\nIntro: ".mb_substr($p['tldr']?:$p['excerpt'],0,400)."\nHeadings: ".implode(' | ',$heads).
  "\n\nOther article(s) keeping \"$kw\":\n- ".implode("\n- ",array_column($peers,'title')).
  "\n\nReturn:\n- focus_keyword: a specific 2–5 word search phrase (long-tail) that real people search, that this article answers better than the other(s), in the article's language. It must differ clearly from \"$kw\".\n- meta_title: 40–60 characters containing the new focus keyword.\n- meta_description: 130–155 characters containing the new focus keyword.\n- reason: one short sentence.";
 $r=aiJson($prompt,aiObject(['focus_keyword'=>['type'=>'string'],'meta_title'=>['type'=>'string'],'meta_description'=>['type'=>'string'],'reason'=>['type'=>'string']],'cannibal'),2000,'low');
 $new=mb_substr(trim((string)$r['focus_keyword']),0,100);
 if($new===''||mb_strtolower($new)===mb_strtolower($kw)||in_array(mb_strtolower($new),$taken,true))throw new RuntimeException('The AI suggested a keyword that is already used. Try again.');
 saveRevision($p,"Before new focus keyword (was “{$kw}”)");
 run('UPDATE reviews SET focus_keyword=?,meta_title=?,meta_description=?,updated_at=? WHERE id=?',[$new,mb_substr(trim($r['meta_title']),0,200),mb_substr(trim($r['meta_description']),0,500),date('c'),$postId]);
 indexNowPing([reviewUrl($p)]);
 return "Focus keyword changed from “{$kw}” to “{$new}”, with a matching SEO title and description. ".trim((string)$r['reason']);
}

// ---- Autopilot: once a day (default 10:00) fix the most important problems on its own and log everything ----
function autopilotLog(string $action, ?int $postId, bool $ok, string $msg): void {
 run('INSERT INTO autopilot_log(day,post_id,action,ok,message,created_at) VALUES (?,?,?,?,?,?)',[date('Y-m-d'),$postId,$action,$ok?1:0,mb_substr($msg,0,1000),date('c')]);
}
function autopilotDue(): bool {
 return setting('autopilot_on')==='1'&&setting('autopilot_last')!==date('Y-m-d')&&(int)date('G')>=(int)setting('autopilot_hour','10');
}
// Works through the diagnosis, worst first, up to N posts a day. Each post is fixed at most once every 14 days.
function runAutopilot(?int $max=null): array {
 run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['autopilot_last',date('Y-m-d')]);
 @set_time_limit(0);$max??=max(1,min(30,(int)setting('autopilot_posts','10')));
 if(!aiAvailable()){autopilotLog('Skipped',null,false,'No AI is connected (Admin › SEO & Code › AI assistant).');return ['No AI connected'];}
 // First run only: hide weak and non-English articles so AdSense sees the strong ones; they come back once rewritten.
 if(setting('adsense_autohide_done')!=='1'){run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['adsense_autohide_done','1']);$n=hideWeakPosts();if($n)autopilotLog('Hid weak articles',null,true,"$n weak or non-English article(s) moved to Drafts; each is rewritten and published again once it scores 75+.");}
 $out=processAiQueue(5);$done=0;
 // Hidden (weak) articles first: rewrite and bring back. Then new articles once a week.
 $h=improveHiddenPosts(max(1,intdiv($max,2)));$out=array_merge($out,$h);$done+=count($h);
 // Pick up new Search Console searches every day (cheap: no autocomplete lookups), then write new articles weekly.
 try{refreshKeywordIdeas(0);}catch(Throwable){}
 $out=array_merge($out,autopilotNewArticles());
 $recent=array_flip(array_column(query("SELECT DISTINCT post_id FROM autopilot_log WHERE ok=1 AND post_id IS NOT NULL AND day>?",[date('Y-m-d',strtotime('-14 days'))]),'post_id'));
 foreach(diagnosePosts() as $d){
  if($done>=$max)break;
  $id=(int)$d['post']['id'];$codes=array_column($d['issues'],1);
  if(!$codes||isset($recent[$id]))continue;
  $done++;$title='“'.$d['post']['title'].'”';
  $steps=[];
  if(in_array('cannibal',$codes,true))$steps[]=['New focus keyword',fn()=>fixCannibal($id)];
  if(in_array('quality',$codes,true))$steps[]=['Quality rewrite',fn()=>rewriteQuality($id)];
  if(array_intersect(['orphan','invisible'],$codes))$steps[]=['Internal links',fn()=>linkOrphan($id)];
  if(!in_array('quality',$codes,true)&&array_intersect(['analyser','thin','stale','page2','missing','ctr','cannibal-gsc'],$codes))$steps[]=['Content & SEO fixes',function()use($id){$f=generateFixes($id);return applyFixes($id,['meta'=>1,'tldr'=>1,'sections'=>array_keys($f['new_sections']??[]),'faq'=>array_keys($f['faq']??[])]);}];
  foreach($steps as [$label,$fn]){
   try{$msg=$fn();autopilotLog($label,$id,true,"$title: $msg");$out[]="$label $title: $msg";}
   catch(Throwable $e){autopilotLog($label,$id,false,"$title: ".$e->getMessage());$out[]="$label $title failed: ".$e->getMessage();}
  }
 }
 autopilotLog($done?'Summary':'Checked',null,true,$done?"Worked on $done post".($done===1?'':'s').' today.':'All posts are in good shape — nothing to fix today.');
 return $out;
}

// ---- Content quality (what AdSense "low value content" reviews and Google's helpful-content system look at) ----
const FILLER_WORDS=['journey','navigating','navigate the','landscape','whether you\'re','unlock','seamless','elevate','delve','in today\'s','fast-paced','ever-evolving','game-changer','look no further','tapestry','embark','realm','it\'s important to note','in conclusion','plethora','myriad','crucial role','when it comes to'];
function qualityRules(): string { return "Quality bar (this decides whether the site is approved for Google AdSense and ranks in Google):\n".
 "- Be specific and practical: concrete examples, real situations, step-by-step instructions, checklists, the questions a reader should ask, common mistakes and how to avoid them, who each option suits and who it does not.\n".
 "- Compare the realistic alternatives (types of products, services or approaches) with honest pros and cons, so the article is useful even to someone who buys nothing.\n".
 "- Write like an experienced human editor: short paragraphs, plain words, direct answers, varied sentences. Never use filler such as: ".implode(', ',FILLER_WORDS).". Avoid stacking hedges (may, might, can help, often).\n".
 "- Mention a brand at most 3–4 times, neutrally, with its limits as well as its strengths; the article must not read like an advert.\n".
 "- Never invent facts: no made-up prices, specs, statistics, test results, quotes or claims of hands-on testing. Give ranges and rules of thumb instead."; }

// Score 0–100 and the reasons, from the article text alone.
function qualityReport(array $p): array {
 $body=(string)$p['body'];$plain=mb_strtolower(preg_replace('/[#*>`_]|\[([^\]]*)\]\([^)]*\)/u',' $1 ',$body));
 $words=max(1,str_word_count($plain));$per=fn(int $n)=>$n*1000/$words;
 $score=100;$why=[];
 // Google: there is no ideal word count; only flag articles too short to answer the topic fully.
 if($words<500){$score-=20;$why[]="only $words words — probably too brief to answer the topic fully";}
 $h2=preg_match_all('/^##\s/m',$body);if($h2<5){$score-=10;$why[]="$h2 sections (aim for 6+)";}
 $fill=0;foreach(FILLER_WORDS as $f)$fill+=substr_count($plain,$f);if($per($fill)>2.5){$score-=15;$why[]="$fill filler phrases (journey, navigating…)";}
 $hedge=0;foreach([' may ',' might ',' can help',' often '] as $h)$hedge+=substr_count($plain,$h);if($per($hedge)>10){$score-=10;$why[]="vague wording ($hedge × may/might/can help/often)";}
 if(!preg_match('/^##\s+(faqs?|frequently asked|häufig|questions fréquentes)/imu',$body)){$score-=10;$why[]='no FAQ section';}
 if(!preg_match('/^\s*(?:[-*]|\d+\.)\s/m',$body)){$score-=5;$why[]='no lists or steps';}
 $brand=trim((string)($p['brand']??''));if($brand!==''&&$per(substr_count($plain,mb_strtolower($brand)))>5){$score-=10;$why[]="mentions “{$brand}” very often (reads like an advert)";}
 if(!preg_match('~\]\(/[a-z0-9-]+\)~',$body)){$score-=5;$why[]='no links to other articles on the site';}
 return [max(0,$score),$why,$words];
}

// Full rewrite to the quality bar, keeping title, URL, language and every existing link.
function rewriteQuality(int $postId): string {
 $p=query('SELECT r.*,c.name AS category FROM reviews r JOIN categories c ON c.id=r.category_id WHERE r.id=?',[$postId])[0]??null;
 if(!$p)throw new RuntimeException('Post not found.');
 [$before,$why]=qualityReport($p);
 preg_match_all('/\[[^\]]+\]\(([^)\s]+)\)/u',$p['body'],$lm);$links=array_values(array_unique($lm[0]));
 $related=array_map(fn($r)=>'- ['.$r['title'].'](/'.$r['slug'].')',query('SELECT title,slug FROM reviews r WHERE '.live().' AND r.id!=? AND category_id=? ORDER BY published_at DESC LIMIT 6',[$postId,$p['category_id']]));
 $prompt="Rewrite this article into a high-quality, genuinely helpful guide. Keep the same topic, title intent and language.\n\nTitle: {$p['title']}\nCategory: {$p['category']}\nFocus keyword: ".($p['focus_keyword']?:'(choose one)')."\n".($p['brand']?"Brand featured: {$p['brand']}\n":'').
  "Problems with the current version: ".($why?implode('; ',$why):'too generic')."\n\n".qualityRules()."\n\n".
  "Structure for body_markdown (as long as the topic needs to be complete and genuinely useful — usually 1,000–2,000 words; never pad or repeat to add length): a 2–3 sentence direct answer first (with the focus keyword); then 6–9 ## sections, several phrased as questions, including a practical checklist or step-by-step section, an honest comparison of the main options or approaches, 'Who it suits / who should skip it' and 'Common mistakes'; then '## Frequently Asked Questions' with 4–6 **Question?** lines each followed by a 2–4 sentence answer; end with '## Final Thoughts'. Use bulleted or numbered lists where they help. No tables, no HTML.\n".
  ($links?"Keep each of these existing links somewhere natural in the text, exactly as written:\n".implode("\n",$links)."\n":'').
  ($related?"Also link naturally to 1–2 of these related articles:\n".implode("\n",$related)."\n":'').
  "\nAlso return: meta_title (40–60 characters with the focus keyword), meta_description (130–155 characters), excerpt (1–2 sentences), tldr (1–3 sentence quick answer, max 300 characters), takeaways (3–5 short lines).\n\nCurrent article:\n".mb_substr($p['body'],0,12000);
 $str=['type'=>'string'];
 $d=aiJson($prompt,aiObject(['body_markdown'=>$str,'meta_title'=>$str,'meta_description'=>$str,'excerpt'=>$str,'tldr'=>$str,'takeaways'=>['type'=>'array','items'=>$str]],'rewrite'),32000,'medium','draft');
 $body=trim(str_replace("\r",'',(string)$d['body_markdown']));
 $missing=array_values(array_filter($links,fn($l)=>!str_contains($body,$l)));
 if($missing)$body.="\n\n## Useful links\n\n".implode("\n",array_map(fn($l)=>'- '.$l,$missing));
 $new=$p;$new['body']=$body;[$after,,$words]=qualityReport($new);
 if($words<500)throw new RuntimeException("The AI rewrite was too short ($words words); the article was not changed. Try again.");
 if($after<$before)throw new RuntimeException("The rewrite scored lower ($after vs $before); the article was not changed.");
 saveRevision($p,"Before quality rewrite (quality $before/100)");
 run('UPDATE reviews SET body=?,meta_title=?,meta_description=?,excerpt=?,tldr=?,takeaways=?,updated_at=? WHERE id=?',[$body."\n",mb_substr(trim($d['meta_title']),0,200),mb_substr(trim($d['meta_description']),0,500),mb_substr(trim($d['excerpt']),0,600),mb_substr(trim($d['tldr']),0,700),implode("\n",array_slice(array_map('trim',$d['takeaways']),0,6)),date('c'),$postId]);
 run('DELETE FROM ai_suggestions WHERE post_id=?',[$postId]);
 if($p['status']==='published')indexNowPing([reviewUrl($p)]);
 return "Rewritten: quality $before → $after/100, $words words. Undo in History if needed.";
}

// ---- AdSense clean-up: hide weak articles while they are improved, bring them back when they pass ----
function hiddenForQuality(): array { return array_map('intval',json_decode(setting('adsense_hidden','[]'),true)?:[]); }
function saveHidden(array $ids): void { run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['adsense_hidden',json_encode(array_values(array_unique($ids)))]); }
// Moves published articles scoring under $min, or not in English, to Drafts (reversible). Returns how many.
function hideWeakPosts(int $min=60): int {
 $ids=hiddenForQuality();$n=0;
 foreach(query("SELECT * FROM reviews r WHERE ".live()) as $p){
  [$q]=qualityReport($p);
  if($q<$min||detectLang($p['title'].' '.$p['body'])!=='en'){run("UPDATE reviews SET status='draft' WHERE id=?",[$p['id']]);$ids[]=(int)$p['id'];$n++;}
 }
 saveHidden($ids);
 return $n;
}
function restoreHiddenPosts(): int {
 $ids=hiddenForQuality();$n=0;
 foreach($ids as $id){run("UPDATE reviews SET status='published' WHERE id=? AND status='draft'",[$id]);$n++;}
 saveHidden([]);
 return $n;
}
// Autopilot step: rewrite hidden articles and publish them again once they score 75+ (English only).
function improveHiddenPosts(int $max): array {
 $out=[];$ids=hiddenForQuality();$left=$ids;
 foreach($ids as $id){
  if($max<=0)break;
  $p=query('SELECT * FROM reviews WHERE id=?',[$id])[0]??null;
  if(!$p||$p['status']!=='draft'){$left=array_diff($left,[$id]);continue;}
  $title='“'.$p['title'].'”';
  if(detectLang($p['title'].' '.$p['body'])!=='en'){continue;}
  $max--;
  try{$msg=rewriteQuality($id);autopilotLog('Quality rewrite',$id,true,"$title (hidden): $msg");$out[]="Quality rewrite $title: $msg";}
  catch(Throwable $e){autopilotLog('Quality rewrite',$id,false,"$title (hidden): ".$e->getMessage());$out[]="Quality rewrite $title failed: ".$e->getMessage();continue;}
  $p=query('SELECT * FROM reviews WHERE id=?',[$id])[0];[$q]=qualityReport($p);
  if($q>=75){run("UPDATE reviews SET status='published',updated_at=? WHERE id=?",[date('c'),$id]);$left=array_diff($left,[$id]);autopilotLog('Published again',$id,true,"$title passes the quality check ($q/100) and is live again.");indexNowPing([reviewUrl($p)]);}
 }
 saveHidden($left);
 return $out;
}
// Autopilot step: new articles from the best keyword ideas, once a week.
function autopilotNewArticles(): array {
 $n=max(0,min(5,(int)setting('autopilot_new_week','0')));
 if(!$n||time()-strtotime(setting('autopilot_new_last')?:'2000-01-01')<7*86400)return [];
 run('INSERT INTO settings(key,value) VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',['autopilot_new_last',date('c')]);
 $out=[];
 foreach(query("SELECT id,keyword FROM keyword_ideas WHERE status='new' AND post_id IS NULL ORDER BY source='search console' DESC,score DESC,impressions DESC LIMIT $n") as $i){
  if(!isTopicKeyword($i['keyword'])){run("UPDATE keyword_ideas SET status='dismissed' WHERE id=?",[$i['id']]);continue;}
  try{
   $id=writeDraft((int)$i['id']);$p=query('SELECT * FROM reviews WHERE id=?',[$id])[0];[$q]=qualityReport($p);
   $pub=setting('autopilot_new_publish')==='1'&&$q>=75;
   if($pub){run("UPDATE reviews SET status='published',published_at=? WHERE id=?",[now(),$id]);indexNowPing([reviewUrl($p)]);}
   $msg='“'.$p['title'].'” written for “'.$i['keyword']."” (quality $q/100) — ".($pub?'published.':'saved as a draft for you to check and publish.');
   autopilotLog('New article',$id,true,$msg);$out[]="New article: $msg";
  }catch(Throwable $e){autopilotLog('New article',null,false,'“'.$i['keyword'].'”: '.$e->getMessage());$out[]='New article failed: '.$e->getMessage();}
 }
 return $out;
}

function undoRevision(int $revId): string {
 $r=query('SELECT * FROM post_revisions WHERE id=?',[$revId])[0]??null;if(!$r)throw new RuntimeException('Revision not found.');
 $cur=query('SELECT * FROM reviews WHERE id=?',[$r['post_id']])[0]??null;if(!$cur)throw new RuntimeException('The post no longer exists.');
 saveRevision($cur,'Before undo');
 run('UPDATE reviews SET title=?,meta_title=?,meta_description=?,tldr=?,takeaways=?,body=?,updated_at=? WHERE id=?',[$r['title'],$r['meta_title'],$r['meta_description'],$r['tldr'],$r['takeaways'],$r['body'],date('c'),$r['post_id']]);
 return 'Restored the version from '.date('M j, g:i a',strtotime($r['created_at'])).'.';
}

function draftSchema(): array {
 $str=['type'=>'string'];
 return aiObject(['title'=>$str,'meta_title'=>$str,'meta_description'=>$str,'focus_keyword'=>$str,'excerpt'=>$str,'tldr'=>$str,
  'takeaways'=>['type'=>'array','items'=>$str],'body_markdown'=>$str],'draft');
}

// Write a full draft for a keyword idea. Saved as a draft for an editor to review, add affiliate links and publish.
function writeDraft(int $ideaId): int {
 $i=query('SELECT * FROM keyword_ideas WHERE id=?',[$ideaId])[0]??null;if(!$i)throw new RuntimeException('Idea not found.');
 $cat=query('SELECT * FROM categories WHERE id=?',[(int)$i['category_id']])[0]??query('SELECT * FROM categories ORDER BY id LIMIT 1')[0];
 $related=array_map(fn($r)=>'- ['.$r['title'].'](/'.$r['slug'].')',query('SELECT title,slug FROM reviews r WHERE '.live().' AND category_id=? ORDER BY published_at DESC LIMIT 6',[$cat['id']]));
 $prompt="Write a complete, genuinely useful article for the search query: \"{$i['keyword']}\" (category: {$cat['name']}).\n\n".
  "Requirements:\n- Markdown in body_markdown, as long as the topic needs to be complete and useful (usually 1,000–2,000 words; never pad or repeat to add length). Start with a 2–3 sentence direct answer that uses the focus keyword. Then 5–8 ## sections (several phrased as questions), at least one bulleted list, practical steps, honest trade-offs and who each option suits. End with a '## Frequently Asked Questions' section (4–5 **Question?** lines, each followed by a short answer) and a short '## Final Thoughts'.\n".
  qualityRules()."\n".
  "- Link naturally to 1–3 of these related articles on our site where relevant (use the exact Markdown links):\n".($related?implode("\n",$related):'(none yet)')."\n".
  "- title: an engaging H1 (max 70 characters). meta_title: 40–60 characters with the focus keyword. meta_description: 130–155 characters with the focus keyword. focus_keyword: the main 2–4 word phrase. excerpt: 1–2 sentences for article cards. tldr: 1–3 sentence quick answer (max 300 characters). takeaways: 3–5 short lines.";
 $d=aiJson($prompt,draftSchema(),32000,'medium','draft');
 $slug=slug($d['title']);$base=$slug;$n=2;while(in_array($slug,RESERVED_SLUGS,true)||query('SELECT id FROM reviews WHERE slug=?',[$slug]))$slug=$base.'-'.$n++;
 $author=(query("SELECT author FROM reviews r WHERE ".live()." GROUP BY author ORDER BY COUNT(*) DESC LIMIT 1")[0]['author']??'Editorial team');
 run('INSERT INTO reviews(category_id,title,slug,excerpt,body,image,score,pros,cons,verdict,author,status,featured,demo,meta_title,meta_description,focus_keyword,tldr,takeaways,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,0,"","","",?,"draft",0,0,?,?,?,?,?,?,?,?)',
  [$cat['id'],mb_substr($d['title'],0,200),$slug,mb_substr($d['excerpt'],0,600),trim($d['body_markdown']),'/assets/hero.jpg',$author,mb_substr($d['meta_title'],0,200),mb_substr($d['meta_description'],0,500),mb_strtolower(mb_substr($d['focus_keyword'],0,100)),mb_substr($d['tldr'],0,700),implode("\n",array_slice($d['takeaways'],0,6)),date('c'),date('c'),now()]);
 $id=(int)db()->lastInsertId();
 run('UPDATE keyword_ideas SET status="drafted",post_id=? WHERE id=?',[$id,$ideaId]);
 return $id;
}

// ---- Queue (AI calls can take a minute; the browser may give up first) ----
function processAiQueue(int $limit=3): array {
 @set_time_limit(600);ignore_user_abort(true);$log=[];
 foreach(query("SELECT id,keyword FROM keyword_ideas WHERE status='queued' ORDER BY id LIMIT ?",[$limit]) as $i){
  try{$pid=writeDraft((int)$i['id']);$log[]="Draft written: {$i['keyword']} (#$pid)";}
  catch(Throwable $e){run("UPDATE keyword_ideas SET status='new' WHERE id=?",[$i['id']]);$log[]="Draft failed for {$i['keyword']}: ".$e->getMessage();}
 }
 foreach(query("SELECT post_id FROM ai_suggestions WHERE data='{\"pending\":true}' ORDER BY created_at LIMIT ?",[$limit]) as $s){
  try{generateFixes((int)$s['post_id']);$log[]="Fixes ready for post #{$s['post_id']}";}
  catch(Throwable $e){run('DELETE FROM ai_suggestions WHERE post_id=?',[$s['post_id']]);$log[]="Fixes failed for post #{$s['post_id']}: ".$e->getMessage();}
 }
 return $log;
}
function queueFixes(int $postId): void { run('INSERT INTO ai_suggestions(post_id,data,created_at) VALUES (?,?,?) ON CONFLICT(post_id) DO UPDATE SET data=excluded.data,created_at=excluded.created_at',[$postId,'{"pending":true}',date('c')]); }

// Optional automatic mode (off by default): rewrite only the SEO title/description of low-CTR pages.
function autoFixMeta(int $max=3): array {
 $log=[];
 foreach(array_slice(array_filter(diagnosePosts(),fn($d)=>in_array('ctr',array_column($d['issues'],1),true)),0,$max) as $d){
  $p=$d['post'];
  if(query("SELECT 1 FROM post_revisions WHERE post_id=? AND note='Before automatic title update' AND created_at>?",[$p['id'],date('c',time()-30*86400)]))continue; // at most monthly per post
  try{
   $r=aiJson("Rewrite the SEO title and meta description of this article to earn more clicks from Google for the search \"".($p['focus_keyword']?:$p['title'])."\". Keep them accurate to the article.\nTitle: {$p['title']}\nCurrent SEO title: ".($p['meta_title']?:$p['title'])."\nCurrent description: ".($p['meta_description']?:$p['excerpt'])."\nExcerpt: {$p['excerpt']}\n\nmeta_title: 40–60 characters with the focus keyword. meta_description: 130–155 characters with the focus keyword.",
    aiObject(['meta_title'=>['type'=>'string'],'meta_description'=>['type'=>'string']],'meta'),2000,'low');
   saveRevision($p,'Before automatic title update');
   run('UPDATE reviews SET meta_title=?,meta_description=?,updated_at=? WHERE id=?',[mb_substr(trim($r['meta_title']),0,200),mb_substr(trim($r['meta_description']),0,500),date('c'),$p['id']]);
   $log[]="Title updated: {$p['title']}";
  }catch(Throwable $e){$log[]="Title update failed for {$p['title']}: ".$e->getMessage();}
 }
 return $log;
}
