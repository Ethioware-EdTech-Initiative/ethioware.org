<?php
/**
 * Adds one line of text (the DOI) to the foot of every page of a PDF.
 *
 * The original bytes are kept and the change is appended as a PDF "incremental update", so nothing
 * the author wrote is re-encoded. The result depends only on the input and the line, which lets the
 * publisher recompute and verify it. Encrypted or unreadable files throw; callers decide what then.
 */
final class JPdfStamp {
 private string $pdf; private array $xref=[]; private array $trailer=[]; private array $objstm=[];
 private bool $streamed=false; private int $startxref=0;

 public static function stamp(string $pdf,string $line): string { return (new self($pdf))->run($line); }

 private function __construct(string $pdf) {
  $this->pdf=$pdf;
  if (!str_starts_with($pdf,'%PDF-')||!preg_match_all('/startxref\s+(\d+)/',$pdf,$m)) throw new RuntimeException('pdf');
  $this->startxref=(int)end($m[1]); $this->readXref($this->startxref,true,[]);
  if (isset($this->trailer['Encrypt'])) throw new RuntimeException('pdf_encrypted');
 }

 // ---- parsing. Values are ['d',[name=>value]], ['a',[value]], ['r',num,gen], ['n',name] or ['x',raw].
 private function space(string $s,int &$i): void {
  while (preg_match('/\G(?:[\x00\t\n\f\r ]+|%[^\r\n]*)/',$s,$m,0,$i)) $i+=strlen($m[0]);
 }
 private function value(string $s,int &$i,int $depth=0): array {
  if ($depth>40) throw new RuntimeException('pdf');
  $this->space($s,$i); $c=$s[$i]??''; if ($c==='') throw new RuntimeException('pdf');
  if (substr($s,$i,2)==='<<') {
   $i+=2; $out=[];
   while (true) {
    $this->space($s,$i); if (substr($s,$i,2)==='>>') { $i+=2; return ['d',$out]; }
    $key=$this->value($s,$i,$depth+1); if ($key[0]!=='n') throw new RuntimeException('pdf');
    $out[$key[1]]=$this->value($s,$i,$depth+1);
   }
  }
  if ($c==='[') {
   $i++; $out=[];
   while (true) { $this->space($s,$i); if (($s[$i]??'')===']') { $i++; return ['a',$out]; } $out[]=$this->value($s,$i,$depth+1); }
  }
  if ($c==='(') {
   $start=$i; $open=0; $n=strlen($s);
   for (;$i<$n;$i++) {
    if ($s[$i]==='\\') { $i++; continue; }
    if ($s[$i]==='(') $open++; elseif ($s[$i]===')'&&--$open===0) { $i++; return ['x',substr($s,$start,$i-$start)]; }
   }
   throw new RuntimeException('pdf');
  }
  if ($c==='<') { $end=strpos($s,'>',$i); if ($end===false) throw new RuntimeException('pdf'); $raw=substr($s,$i,$end+1-$i); $i=$end+1; return ['x',$raw]; }
  if ($c==='/') { preg_match('/\G\/([^\x00\t\n\f\r ()<>\[\]{}\/%]*)/',$s,$m,0,$i); $i+=strlen($m[0]); return ['n',$m[1]]; }
  if (preg_match('/\G(\d+)[\x00\t\n\f\r ]+(\d+)[\x00\t\n\f\r ]+R(?![A-Za-z0-9])/',$s,$m,0,$i)) { $i+=strlen($m[0]); return ['r',(int)$m[1],(int)$m[2]]; }
  if (preg_match('/\G[^\x00\t\n\f\r ()<>\[\]{}\/%]+/',$s,$m,0,$i)) { $i+=strlen($m[0]); return ['x',$m[0]]; }
  throw new RuntimeException('pdf');
 }
 /** Parses "n g obj <value> [stream]" at an offset. Returns [value, decoded stream or null]. */
 private function objectAt(int $offset,bool $wantStream=false): array {
  $i=$offset; if (!preg_match('/\G\s*\d+\s+\d+\s+obj/',$this->pdf,$m,0,$i)) throw new RuntimeException('pdf');
  $i+=strlen($m[0]); $value=$this->value($this->pdf,$i);
  if (!$wantStream) return [$value,null];
  $this->space($this->pdf,$i); if (!preg_match('/\Gstream\r?\n/',$this->pdf,$m,0,$i)) throw new RuntimeException('pdf');
  $i+=strlen($m[0]); $dict=$value[1]; $data=substr($this->pdf,$i,$this->number($dict['Length']??null));
  $filter=$this->resolve($dict['Filter']??null); if ($filter&&$filter[0]==='a') { if (count($filter[1])>1) throw new RuntimeException('pdf'); $filter=$filter[1][0]??null; }
  if ($filter) {
   if ($filter[1]!=='FlateDecode') throw new RuntimeException('pdf');
   $data=@gzuncompress($data,64*1024*1024); if ($data===false) throw new RuntimeException('pdf');
  }
  $parms=$this->resolve($dict['DecodeParms']??null); if ($parms&&$parms[0]==='a') $parms=$this->resolve($parms[1][0]??null);
  if ($parms&&$parms[0]==='d'&&isset($parms[1]['Predictor'])&&$this->number($parms[1]['Predictor'])>=10) $data=$this->unpredict($data,isset($parms[1]['Columns'])?$this->number($parms[1]['Columns']):1);
  return [$value,$data];
 }
 /** Undoes PNG row filters (one byte per column), as used by cross-reference streams. */
 private function unpredict(string $data,int $columns): string {
  $out=''; $previous=array_fill(0,$columns,0);
  foreach (str_split($data,$columns+1) as $row) {
   $type=ord($row[0]); $current=array_fill(0,$columns,0);
   for ($k=0;$k<$columns&&$k+1<strlen($row);$k++) {
    $left=$k?$current[$k-1]:0; $up=$previous[$k]; $corner=$k?$previous[$k-1]:0;
    if ($type===4) { $p=$left+$up-$corner; $a=abs($p-$left); $b=abs($p-$up); $c=abs($p-$corner); $add=($a<=$b&&$a<=$c)?$left:($b<=$c?$up:$corner); }
    else $add=[0,$left,$up,intdiv($left+$up,2)][$type]??0;
    $current[$k]=(ord($row[$k+1])+$add)&255;
   }
   $out.=pack('C*',...$current); $previous=$current;
  }
  return $out;
 }
 private function readXref(int $offset,bool $newest,array $seen): void {
  if (isset($seen[$offset])||count($seen)>50) return; $seen[$offset]=true;
  $i=$offset; $this->space($this->pdf,$i);
  if (substr($this->pdf,$i,4)==='xref') {
   $i+=4;
   while (preg_match('/\G\s*(\d+)\s+(\d+)[ \t]*\r?\n?/',$this->pdf,$m,0,$i)) {
    $i+=strlen($m[0]); $num=(int)$m[1];
    for ($k=0;$k<(int)$m[2];$k++,$num++) {
     if (!preg_match('/\G\s*(\d{10}) (\d{5}) ([nf])/',$this->pdf,$e,0,$i)) throw new RuntimeException('pdf');
     $i+=strlen($e[0]); if (!isset($this->xref[$num])) $this->xref[$num]=$e[3]==='n'?[1,(int)$e[1],(int)$e[2]]:[0,0,0];
    }
   }
   $this->space($this->pdf,$i); if (substr($this->pdf,$i,7)!=='trailer') throw new RuntimeException('pdf');
   $i+=7; $trailer=$this->value($this->pdf,$i)[1];
   // Hybrid files list their compressed objects in a second, stream-format table.
   if (isset($trailer['XRefStm'])) $this->readXref($this->number($trailer['XRefStm']),false,$seen);
  } else {
   [$value,$data]=$this->objectAt($offset,true); $trailer=$value[1]; if ($newest) $this->streamed=true;
   $w=array_map(fn($v)=>$this->number($v),$trailer['W'][1]); $size=$this->number($trailer['Size']);
   $index=isset($trailer['Index'])?array_map(fn($v)=>$this->number($v),$trailer['Index'][1]):[0,$size];
   $at=0; $row=array_sum($w);
   for ($s=0;$s+1<count($index);$s+=2) for ($k=0;$k<$index[$s+1];$k++,$at+=$row) {
    if ($at+$row>strlen($data)) break 2;
    $field=[]; $p=$at; foreach ($w as $n=>$width) { $v=0; for ($b=0;$b<$width;$b++) $v=($v<<8)|ord($data[$p++]); $field[$n]=($n===0&&!$width)?1:$v; }
    $num=$index[$s]+$k; if (!isset($this->xref[$num])) $this->xref[$num]=[$field[0],$field[1],$field[2]];
   }
  }
  foreach ($trailer as $key=>$v) if (!isset($this->trailer[$key])) $this->trailer[$key]=$v;
  if (isset($trailer['Prev'])) $this->readXref($this->number($trailer['Prev']),false,$seen);
 }
 private function get(int $num): ?array {
  $entry=$this->xref[$num]??null; if (!$entry||!$entry[0]) return null;
  if ($entry[0]===1) return $this->objectAt($entry[1])[0];
  $container=$entry[1];
  if (!isset($this->objstm[$container])) {
   $where=$this->xref[$container]??null; if (!$where||$where[0]!==1) throw new RuntimeException('pdf');
   [$value,$data]=$this->objectAt($where[1],true); $count=$this->number($value[1]['N']); $first=$this->number($value[1]['First']);
   preg_match_all('/\d+/',substr($data,0,$first),$m); $at=[];
   for ($k=0;$k<$count;$k++) $at[(int)$m[0][2*$k]]=$first+(int)$m[0][2*$k+1];
   $this->objstm[$container]=[$data,$at];
  }
  [$data,$at]=$this->objstm[$container]; if (!isset($at[$num])) return null;
  $i=$at[$num]; return $this->value($data,$i);
 }
 private function resolve(?array $v): ?array { for ($k=0;$v&&$v[0]==='r'&&$k<8;$k++) $v=$this->get($v[1]); return $v; }
 private function number(?array $v): int { $v=$this->resolve($v); if (!$v||$v[0]!=='x'||!is_numeric($v[1])) throw new RuntimeException('pdf'); return (int)$v[1]; }

 private function write(array $v): string {
  switch ($v[0]) {
   case 'n': return '/'.$v[1];
   case 'r': return $v[1].' '.$v[2].' R';
   case 'a': return '['.implode(' ',array_map(fn($x)=>$this->write($x),$v[1])).']';
   case 'd': $s='<<'; foreach ($v[1] as $k=>$x) $s.=' /'.$k.' '.$this->write($x); return $s.' >>';
   default: return $v[1];
  }
 }

 /** Leaf pages as [object number, generation, dictionary, inherited values]. */
 private function pages(array $ref,array $inherited,array &$out,array &$seen): void {
  if ($ref[0]!=='r'||isset($seen[$ref[1]])||count($out)>2000) return; $seen[$ref[1]]=true;
  $node=$this->get($ref[1]); if (!$node||$node[0]!=='d') throw new RuntimeException('pdf'); $d=$node[1];
  if (isset($d['Kids'])) {
   foreach (['Resources','MediaBox','CropBox','Rotate'] as $key) if (isset($d[$key])) $inherited[$key]=$d[$key];
   foreach ($this->resolve($d['Kids'])[1] as $kid) $this->pages($kid,$inherited,$out,$seen);
  } else $out[]=[$ref[1],$ref[2],$d,$inherited];
 }

 private function run(string $line): string {
  $root=$this->resolve($this->trailer['Root']??null); if (!$root||!isset($root[1]['Pages'])) throw new RuntimeException('pdf');
  $pages=[]; $seen=[]; $this->pages($root[1]['Pages'],[],$pages,$seen); if (!$pages) throw new RuntimeException('pdf');
  $next=max($this->number($this->trailer['Size']),max(array_keys($this->xref))+1);
  $objects=[];                                    // number => [generation, body]
  $add=function(string $body) use (&$objects,&$next): array { $objects[$next]=[0,$body]; return ['r',$next++,0]; };
  $stream=fn(string $data): string => '<< /Length '.strlen($data)." >>\nstream\n".$data."\nendstream";
  $font=$add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
  $save=$add($stream('q'));                       // isolates whatever graphics state the page leaves behind
  $text=str_replace(['\\','(',')'],['\\\\','\\(','\\)'],preg_replace('/[^\x20-\x7e]/','-',$line));
  $overlays=[];
  foreach ($pages as [$num,$gen,$page,$inherited]) {
   $boxValue=$this->resolve($page['CropBox']??$inherited['CropBox']??$page['MediaBox']??$inherited['MediaBox']??null);
   if (!$boxValue||count($boxValue[1])!==4) throw new RuntimeException('pdf');
   $box=array_map(fn($v)=>(float)$this->resolve($v)[1],$boxValue[1]);
   [$x0,$y0,$x1,$y1]=[min($box[0],$box[2]),min($box[1],$box[3]),max($box[0],$box[2]),max($box[1],$box[3])];
   $rotate=isset($page['Rotate'])||isset($inherited['Rotate'])?(($this->number($page['Rotate']??$inherited['Rotate'])%360)+360)%360:0;
   $size=8; $width=strlen($line)*$size*0.5; $margin=10;
   $matrix=match ($rotate) {
    90=>[0,1,-1,0,$x1-$margin,($y0+$y1-$width)/2], 180=>[-1,0,0,-1,($x0+$x1+$width)/2,$y1-$margin],
    270=>[0,-1,1,0,$x0+$margin,($y0+$y1+$width)/2], default=>[1,0,0,1,($x0+$x1-$width)/2,$y0+$margin],
   };
   $tm=implode(' ',array_map(fn($n)=>rtrim(rtrim(number_format($n,2,'.',''),'0'),'.'),$matrix));
   $overlays[$tm]??=$add($stream("Q\nq BT /EwDoi $size Tf 0.28 0.33 0.42 rg $tm Tm ($text) Tj ET Q"));

   $contents=$page['Contents']??null; $list=[];
   if ($contents) { $target=$this->resolve($contents); $list=$target&&$target[0]==='a'?$target[1]:[$contents]; }
   $page['Contents']=['a',array_merge([$save],$list,[$overlays[$tm]])];
   $resources=$this->resolve($page['Resources']??$inherited['Resources']??null); $resources=$resources&&$resources[0]==='d'?$resources[1]:[];
   $fonts=$this->resolve($resources['Font']??null); $fonts=$fonts&&$fonts[0]==='d'?$fonts[1]:[];
   $fonts['EwDoi']=$font; $resources['Font']=['d',$fonts]; $page['Resources']=['d',$resources];
   $objects[$num]=[$gen,$this->write(['d',$page])];
  }

  $out=$this->pdf; if (substr($out,-1)!=="\n") $out.="\n";
  ksort($objects); $offsets=[];
  foreach ($objects as $num=>[$gen,$body]) { $offsets[$num]=[strlen($out),$gen]; $out.="$num $gen obj\n$body\nendobj\n"; }
  $keep=[]; foreach (['Root','Info','ID'] as $key) if (isset($this->trailer[$key])) $keep[$key]=$this->trailer[$key];
  $keep['Prev']=['x',(string)$this->startxref]; $start=strlen($out);
  if ($this->streamed) {
   $offsets[$next]=[$start,0]; ksort($offsets); $rows=''; $index=[];
   foreach ($offsets as $num=>[$offset,$gen]) { $rows.=pack('CNn',1,$offset,$gen); array_push($index,['x',(string)$num],['x','1']); }
   $dict=['Type'=>['n','XRef'],'Size'=>['x',(string)($next+1)],'W'=>['a',[['x','1'],['x','4'],['x','2']]],'Index'=>['a',$index],'Length'=>['x',(string)strlen($rows)]]+$keep;
   $out.="$next 0 obj\n".$this->write(['d',$dict])."\nstream\n".$rows."\nendstream\nendobj\n";
  } else {
   $out.="xref\n";
   foreach ($offsets as $num=>[$offset,$gen]) $out.=sprintf("%d 1\n%010d %05d n \n",$num,$offset,$gen);
   $out.="trailer\n".$this->write(['d',['Size'=>['x',(string)$next]]+$keep])."\n";
  }
  return $out."startxref\n$start\n%%EOF\n";
 }
}
