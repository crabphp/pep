<?php // link(): every branch, call and address must reach the marker behind its label, near and past the limits
require __DIR__.'/../../src/autoload.php'; use Pep\Arm64\Assembler; ini_set('memory_limit','1600M');
$codeP=new ReflectionProperty(Assembler::class,'code');
function check(Assembler $a, array $want, int $base): array { // walk
  [$c,$data]=$a->link($base,65536); $n=strlen($c); $kinds=[]; $i=0; $w=fn(int $p)=>unpack('V',$c,$p)[1]; $sx=fn(int $v,int $b)=>$v>=(1<<$b-1)?$v-(1<<$b):$v;
  $marks=$want['pos']; // instruction walk: only looks at places announced by a tag word 0xd4400000|id (hlt) before each branch
  $bad=0; $off=0; foreach($want['tags'] as $id=>[$label,$kind]){ $tag=pack('V',0xd4400000|$id<<5); $p=strpos($c,$tag,$off); while($p%4) $p=strpos($c,$tag,$p+1); $off=$p+4; $p+=4; $x=$w($p); $form='near'; $inv=null;
    if(($x&0xff000010)===0x54000000){ $cc=$x&15; $t=$p+4*$sx(($x>>5)&0x7ffff,19); if($kind!==$cc){ if($cc!==($kind^1)){ $bad++; echo "cc\n"; continue; } $after=$t; $p+=4; $x=$w($p); $form='pair'; $kindp='';} else { $form='cond'; goto done; } }
    if(($x&0x7c000000)===0x14000000){ $t=$p+4*$sx($x&0x3ffffff,26); if((($x>>31)&1)!==(int)($kind==='link')) $bad++; $end=$p+4; }
    else { $lo=($x>>5)&0xffff; $y=$w($p+4); $hi=($y>>5)&0xffff; $t=($hi<<16|$lo)-$base; $z=$w($p+8); if($z!==($kind==='link'?0xd63f0200:0xd61f0200)||($x&0xffe0001f)!==0xd2800010||($y&0xffe0001f)!==0xf2a00010) {$bad++; echo "abs\n";} $form.='-abs'; $end=$p+12; }
    if(str_starts_with($form,'pair')&&$after!==$end){ $bad++; echo "skip\n"; }
    done: if($t<0||$t+4>$n||$w($t)!==(0xd4200000|$marks[$label]<<5)) { $bad++; echo "target $form tag $id ",dechex($t),"\n"; }
    $kinds[$form]=($kinds[$form]??0)+1; }
  return [$bad,$kinds];
}
function build(array $plan): array { global $codeP; $a=new Assembler; $w=['pos'=>[],'tags'=>[]]; $m=0;$t=0; foreach($plan as [$k,$x,$y]) { if($k==='pad') $codeP->setValue($a,$codeP->getValue($a).str_repeat("\x1f\x20\x03\xd5",$x)); elseif($k==='label'){ $a->label($x); $a->word(0xd4200000|($w['pos'][$x]=$m++)<<5); } else { $a->word(0xd4400000|$t<<5); $w['tags'][$t++]=[$x,$y===''?'':($y==='link'?'link':Assembler::condition($y))]; $a->b($x,$y); } } return [$a,$w]; }
$tot=0;$bad=0;$all=[]; mt_srand(3);
for($r=0;$r<120;$r++){ $plan=[]; $L=mt_rand(2,12); $labels=range(0,$L-1); $items=[]; foreach($labels as $l) $items[]=['label',"l$l",0]; for($i=mt_rand(3,60);$i--;) $items[]=['b',"l".mt_rand(0,$L-1),mt_rand(0,4)?Assembler::CONDITIONS[mt_rand(0,13)]:(mt_rand(0,1)?'':'link')]; shuffle($items); $cut=mt_rand(1,count($items)-1); foreach($items as $i=>$it){ if($i===$cut) $plan[]=['pad',262144-mt_rand(0,130),0]; $plan[]=$it; }
  [$a,$w]=build($plan); [$b,$k]=check($a,$w,0x400120); $bad+=$b; foreach($k as $n=>$c) $all[$n]=($all[$n]??0)+$c; }
echo "1 MiB: bad $bad ",json_encode($all),"\n";
$plan=[['b','end','eq'],['b','end','link'],['b','end',''],['label','start',0],['pad',33554432+100,0],['label','end',0],['b','start','ne'],['b','start','link'],['b','start','']];
[$a,$w]=build($plan); echo "128 MiB: ",json_encode(check($a,$w,0x400120)),' peak ',memory_get_peak_usage()>>20,"\n";
unset($a); gc_collect_cycles(); $p2=[]; foreach([-3,-2,-1,0,1,2,3] as $d) { [$a,$w]=build([['b','e',''],['b','e','lt'],['pad',33554432+$d-4,0],['label','e',0]]); echo $d,json_encode(check($a,$w,0x400120)),' '; unset($a);} echo "\n"; exit($bad === 0 ? 0 : 1);
