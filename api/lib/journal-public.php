<?php
require_once __DIR__.'/journal.php';
function j_h($s): string { return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function j_public_db(): ?mysqli {
 if (!ew_enabled('JOURNAL_READ_ENABLED')) return null; return ew_db();
}
function j_article(mysqli $db,string $id,int $version=0): ?array {
 return j_one($db,"SELECT m.*,v.number,v.snapshot,v.doi,v.concept_doi,v.record_id,v.posted_at AS version_posted_at FROM journal_manuscripts m JOIN journal_versions v ON v.manuscript_id=m.id AND v.number=".($version?'?':'m.public_version')." WHERE m.id=? AND v.state='posted'",$version?[$version,$id]:[$id]);
}
function j_search(mysqli $db,array $query,int $page): array {
 $where="v.state='posted'"; $args=[]; $q=ew_text($query,'q',200);
 if ($q!=='') { $where.=' AND (JSON_UNQUOTE(JSON_EXTRACT(v.snapshot,\'$.title\')) LIKE ? OR JSON_EXTRACT(v.snapshot,\'$.authors[*].name\') LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(v.snapshot,\'$.keywords\')) LIKE ?)'; $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$q).'%'; $where=str_replace('LIKE ?','LIKE ? ESCAPE \'!\'',$where); array_push($args,$like,$like,$like); }
 $subject=ew_text($query,'subject',60); if ($subject!=='') { $where.=" AND JSON_UNQUOTE(JSON_EXTRACT(v.snapshot,'$.subject'))=?"; $args[]=$subject; }
 $year=ew_text($query,'year',4); if (preg_match('/^20[0-9]{2}$/D',$year)) { $where.=' AND YEAR(v.posted_at)=?'; $args[]=$year; }
 $state=ew_text($query,'status',20); if (in_array($state,['none','accepted','published'],true)) { $where.=' AND m.external_state=?'; $args[]=$state; }
 $join=' FROM journal_manuscripts m JOIN journal_versions v ON v.manuscript_id=m.id AND v.number=m.public_version WHERE '.$where;
 $count=(int)j_one($db,'SELECT COUNT(*) AS n'.$join,$args)['n'];
 return ['total'=>$count,'rows'=>j_all($db,'SELECT m.id,m.external_state,m.publisher_name,v.number,v.snapshot,v.posted_at'.$join.' ORDER BY v.posted_at DESC,m.id LIMIT 12 OFFSET '.(($page-1)*12),$args)];
}
function j_bibtex(array $p,array $d): string {
 $escape=static fn($s)=>strtr($s,['\\'=>'\\textbackslash{}','{'=>'\\{','}'=>'\\}','%'=>'\\%','&'=>'\\&','_'=>'\\_','#'=>'\\#',"\n"=>' ']);
 return '@misc{ethioware'.$p['id'].'v'.$p['number'].",\n  title = {".$escape($d['title'])."},\n  author = {".$escape(implode(' and ',array_column($d['authors'],'name')))."},\n  year = {".substr($p['version_posted_at'],0,4)."},\n  doi = {".$escape($p['doi'])."},\n  note = {Preprint. Not peer reviewed. Version ".$p['number']."},\n  url = {https://ethioware.org/ethioware-journal/articles/".$p['id'].'/versions/'.$p['number']."}\n}\n";
}
function j_ris(array $p,array $d): string {
 $clean=static fn($s)=>str_replace(["\r","\n"],' ',(string)$s);
 $s="TY  - UNPB\r\nTI  - ".$clean($d['title'])."\r\n"; foreach ($d['authors'] as $a) $s.='AU  - '.$clean($a['name'])."\r\n";
 return $s.'PY  - '.substr($p['version_posted_at'],0,4)."\r\nDO  - ".$clean($p['doi'])."\r\nN1  - Preprint. Not peer reviewed. Version ".$p['number']."\r\nER  - \r\n";
}
