<?php
declare(strict_types=1);

// Only public catalog identifiers and display labels, never stream/OAuth secrets.
function ytModelCatalogData(string $channel,string $agent,array $inventory,array $catalog): array {
    $data=['channel'=>$channel,'agent'=>$agent,'streams'=>[],'playlists'=>[],'profiles'=>[]];
    foreach(['streams','playlists'] as $kind){
        foreach(($inventory[$kind]??[]) as $item){
            if(is_array($item)&&ytId($item['id']??null)&&is_string($item['title']??null))
                $data[$kind][]=['id'=>$item['id'],'title'=>$item['title']];
        }
    }
    foreach(($catalog['profiles']['names']??[]) as $name)
        if(obsNameValid($name))$data['profiles'][]=$name;
    $data['ready']=!empty($data['streams'])&&!empty($data['profiles']);
    return $data;
}
function ytModelCatalogToken(array $data): string {
    global $key;
    return hash_hmac('sha256','sc-youtube-model-catalog-v1:'.json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$key);
}
function ytModelCatalog(string $channel,string $agent): array {
    if(!ytId($channel,64)||!scheduleId($agent))throw new DomainException('Canale o regia non validi.');
    $c=q('SELECT id,inventory FROM sc_yt_channels WHERE id=?',[$channel])->fetch();
    $a=q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL',[$agent])->fetchColumn();
    if(!$c||$c['id']!==$channel||$a!==$agent)throw new DomainException('Canale o regia non disponibili.');
    $data=ytModelCatalogData($channel,$agent,ytInventoryStored($c),catalogForAgent($agent));
    return $data+['token'=>ytModelCatalogToken($data)];
}
