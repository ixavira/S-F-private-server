<?php
// Offline provider fixtures. No network, wallet or order database.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../sf/payment.php';

function checkReceipt($ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

$tx = static fn($id, $height, $amount) => [
    'txid'=>$id, 'status'=>['confirmed'=>$height > 0, 'block_height'=>$height],
    'vout'=>[['scriptpubkey_address'=>'other','value'=>99999], ['scriptpubkey_address'=>'fixture','value'=>$amount]]
];
$txs = [$tx('older', 100, 60), $tx('recent', 104, 40), $tx('pending', 0, 100)];
foreach ([$txs,array_reverse($txs)] as $batch) {
    $outputs = sf_pay_outputs(array_merge($batch, $batch), 'fixture', 104);
    $r = sf_pay_receipts($outputs, 200, 3, 100);
    checkReceipt($r===['received'=>200,'eligible'=>60,'confirmations'=>1], 'mixed confirmations, duplicate pages and unrelated outputs');
    checkReceipt(sf_pay_receipts($outputs,200,3,101)['confirmations']===0, 'pending funds never establish depth');
    checkReceipt(sf_pay_receipts($outputs,200,3,60)['confirmations']===5, 'a later small receipt cannot hold up an already paid order');
}
$r = sf_pay_receipts(sf_pay_outputs($txs,'fixture',106),200,3,100);
checkReceipt($r['eligible']===100 && $r['confirmations']===3, 'second receipt reaches threshold');
checkReceipt(sf_pay_receipts([[100,0]],100,0,100)['eligible']===0, 'pending only');
$raw = [['hash'=>'a','block_height'=>100,'out'=>[['addr'=>'fixture','value'=>7],['addr'=>'fixture','value'=>9]]]];
checkReceipt(sf_pay_receipts(sf_pay_outputs($raw,'fixture',104,true),16,5,16)['eligible']===16,'multiple outputs in one transaction');
$ref = ['tx_hash'=>'b','tx_input_n'=>-1,'tx_output_n'=>1,'confirmations'=>6,'value'=>200];
$refs = sf_pay_blockcypher_outputs([$ref,$ref,['tx_input_n'=>0]+$ref,['tx_output_n'=>-1]+$ref]);
checkReceipt(count($refs)===1 && sf_pay_receipts($refs,200,6,200)['eligible']===200,'incoming references only');
try {
    sf_pay_receipts([[300,10]],10,3,10);
    throw new RuntimeException('invalid totals accepted');
} catch (UnexpectedValueException $e) { checkReceipt(true, 'inconsistent totals rejected'); }
