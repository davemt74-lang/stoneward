<?php
declare(strict_types=1);

use VP3\Ownership\Policy;

require_once __DIR__.'/vp3-ownership-policy.php';

/**
 * Protected lines cannot travel through the digital-album, merchandise or
 * vinyl purchase paths. Reject the entire cart before repricing or reserving.
 * The disabled phase-one type has no fallback and accepts no client override.
 */
function sf_vp3_edition_in_cart(array $items):bool {
    foreach($items as $line){
        if(is_array($line)&&Policy::protectedLine($line))return true;
    }
    return false;
}

function sf_vp3_edition_in_quote(array $quote):bool {
    return Policy::protectedLine($quote)||sf_vp3_edition_in_cart((array)($quote['items']??[]));
}

function sf_vp3_require_legacy_checkout(array $quote):void {
    if(sf_vp3_edition_in_quote($quote))
        throw new InvalidArgumentException('Protected .vp3 editions are unavailable for purchase.');
}

/**
 * Keep guest email matching limited to existing products. A signed-in payer
 * receives a billing projection only, even on a mixed order. No stored line
 * labels, recipient, shipping address, references or arbitrary metadata.
 */
function sf_vp3_edition_invoice(array $order):array {
    $quote=$order['quote']??[];
    $lines=[];
    foreach((array)($quote['items']??[]) as $line){
        if(!is_array($line))continue;
        $protected=Policy::protectedLine($line);
        $lines[]=['type'=>$protected?Policy::ITEM:'other','label'=>$protected?'Protected .vp3 edition':'Other item',
            'price_cents'=>(int)($line['price_cents']??0),'quantity'=>(int)($line['quantity']??1)];
    }
    return [
        'id'=>$order['id'],'user_id'=>(int)$order['user_id'],
        'created_at'=>(string)($order['created_at']??''),'status'=>(string)($order['status']??''),
        'quote'=>['items'=>$lines,'currency'=>(string)($quote['currency']??''),
            'total_cents'=>(int)($quote['total_cents']??0),'physical'=>!empty($quote['physical'])],
        'payment'=>['status'=>(string)($order['payment']['status']??'')],
        'fulfillment'=>['status'=>(string)($order['fulfillment']['status']??'pending')],
    ];
}
