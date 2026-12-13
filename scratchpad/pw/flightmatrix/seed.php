<?php
// Seed flights booking drafts for every (trip-type × pax-combo) scenario.
// Reuses a real draft's flight_data (so the page renders fully) but overrides
// search_params per scenario. Prints JSON: [{hash,label,trip,adults,children,infants,domestic}]
require '/Applications/XAMPP/xamppfiles/htdocs/goglobia/vendor/autoload.php';
$db = new \Medoo\Medoo(['type'=>'mysql','host'=>'localhost','database'=>'goglobia','username'=>'root','password'=>'','socket'=>'/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock']);

// Base flight_data from a real draft
$base = $db->get('logs_bookings', 'data', ['hash' => 'ebb53b5763d8c5f7']);
$baseJson = json_decode($base, true);
$flightData = $baseJson['flight_data'] ?? [];

// Deterministic hash generator (no random — argv seed)
$mk = function($i){ return substr(hash('sha256', 'flightmatrix-seed-'.$i), 0, 16); };

// Pax combos to cover (adults>=1 always; children/infants 0..2; infants<=adults is the real rule but we test the form regardless)
$combos = [
  ['a'=>1,'c'=>0,'i'=>0,'n'=>'1A'],
  ['a'=>2,'c'=>0,'i'=>0,'n'=>'2A'],
  ['a'=>1,'c'=>1,'i'=>0,'n'=>'1A1C'],
  ['a'=>1,'c'=>0,'i'=>1,'n'=>'1A1I'],
  ['a'=>2,'c'=>1,'i'=>1,'n'=>'2A1C1I'],
  ['a'=>2,'c'=>2,'i'=>2,'n'=>'2A2C2I'],
  ['a'=>1,'c'=>2,'i'=>0,'n'=>'1A2C'],
  ['a'=>3,'c'=>0,'i'=>0,'n'=>'3A'],
];
// Routes: domestic (Nigeria->Nigeria) and international (Nigeria->UK)
$routes = [
  ['o'=>'ABV','d'=>'KAN','domestic'=>true,'n'=>'DOM'],
  ['o'=>'LOS','d'=>'LHR','domestic'=>false,'n'=>'INTL'],
];

$out = []; $idx = 0;
foreach ($routes as $r) {
  foreach ($combos as $c) {
    $idx++;
    $hash = $mk($idx);
    $sp = [
      'origin'=>$r['o'],'destination'=>$r['d'],'type'=>'oneway','class'=>'economy','currency'=>'NGN',
      'departure_date'=>'2027-01-15','adults'=>(string)$c['a'],'childrens'=>(string)$c['c'],'infants'=>(string)$c['i'],
    ];
    $data = ['flight_data'=>$flightData,'search_params'=>$sp,'type'=>'oneway','created_at'=>date('Y-m-d H:i:s')];
    // upsert
    $exists = $db->get('logs_bookings','hash',['hash'=>$hash]);
    if ($exists) $db->update('logs_bookings',['data'=>json_encode($data)],['hash'=>$hash]);
    else $db->insert('logs_bookings',['hash'=>$hash,'data'=>json_encode($data),'created_at'=>date('Y-m-d H:i:s')]);
    $out[] = ['hash'=>$hash,'label'=>$r['n'].'-'.$c['n'],'trip'=>$r['n'],'adults'=>$c['a'],'children'=>$c['c'],'infants'=>$c['i'],'domestic'=>$r['domestic']];
  }
}
echo json_encode($out);
