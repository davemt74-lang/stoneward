"""Select published Living Album entries on a disposable Stoneward. No production endpoints."""
import json
from pathlib import Path
import runpy
import sqlite3
import struct
import zlib

fixture=runpy.run_path(str(Path(__file__).with_name('vp3-builder-stoneward.py')))
action,update=fixture['action'],fixture['update']


def solid_png(tone):
    def section(kind,data):
        body=kind+data
        return struct.pack('>I',len(data))+body+struct.pack('>I',zlib.crc32(body))
    return (b'\x89PNG\r\n\x1a\n'+section(b'IHDR',struct.pack('>IIBBBBB',1200,600,8,2,0,0,0))
            +section(b'IDAT',zlib.compress((b'\0'+bytes([tone,64,90])*1200)*600))+section(b'IEND',b''))


with fixture['serve']() as (site,base):
    client=fixture['stream']['Client'](base)
    client.login('artist')
    releases=site/'data/releases.json'
    products=json.loads(releases.read_bytes())
    products[0]['liner_notes']='Original offline liner notes'
    releases.write_text(json.dumps(products))
    for i in range(4):
        (site/f'storage/media/image{i}.png').write_bytes(solid_png(25*i))
    fixture['cli'](site,"""
        $g=sf_gallery_save(['title'=>'Rehearsal','summary'=>'A gallery','release_id'=>'release-0'],1);
        for($i=0;$i<4;$i++){
            $a=sf_media_register_existing_file("storage/media/image$i.png","image$i.png",1);
            sf_db()->prepare("UPDATE media_assets SET alt_text=?,credit='Test studio' WHERE id=?")
                ->execute(["Photograph $i",$a['id']]);
            sf_media_attach((int)$a['id'],'photo_gallery',(string)$g['id'],$i?'photo':'cover',
                ['public_visible'=>true,'download_allowed'=>$i!==3]);
        }
        $g['status']='published';
        sf_gallery_save($g,1);
    """)
    draft=action(client,'create',{'kind':'album','request':'2'*32,'release':'release-0'})['draft']
    def choices():
        return action(client,'snapshots',{'id':draft['id']})['items']
    items=choices()
    assert sum(t['type']=='photo' for t in items)==3,items
    assert all(set(t)=={'id','type','title'} for t in items)
    def select(kind):
        return next(t['id'] for t in items if t['type']==kind)
    update(client,'snapshot',draft,409,choice=select('live'))
    update(client,'snapshot',draft,422,choice='../../other.mp4')
    draft=update(client,'snapshot',draft,choice=select('page'))
    draft=update(client,'snapshot',draft,choice=select('photo'))
    assert draft['booklet'][0]['body']=='Original offline liner notes'
    assert draft['photos'][0]['alt']=='Photograph 0' and draft['photos'][0]['caption']=='Test studio'
    (site/'storage/media/image0.png').write_bytes(solid_png(200))
    update(client,'snapshot',draft,409,choice=select('photo'))
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE photo_galleries SET status='draft'")
    products[0]['liner_notes']='New story'
    releases.write_text(json.dumps(products))
    assert not any(i['type']=='photo' for i in choices())
    update(client,'snapshot',draft,409,choice=select('page'))
    assert action(client,'open',{'id':draft['id']})['draft']==draft
    ref=draft['photos'][0]['source']
    assert client.get(f"admin/api/vp3-builder.php?op=file&id={draft['id']}&name=photo&source={ref}")[2]==solid_png(0)
    print('PASS public Living Album copies, online-only exclusions, source change rejection and frozen gallery bytes')
