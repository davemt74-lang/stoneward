/* Stations draw only from the playable catalog. The host supplies consent-filtered history. */
(() => {
  'use strict';
  function create(songs, taste) {
    const index=new Map(songs.map(t=>[t.id,t]));
    const tags=new Map();
    const keys=new Map();
    for(const song of songs){
      const set=new Set();
      for(const field of ['genres','moods']){
        for(const label of song[field]||[]){
          const key=field+':'+label.toLowerCase();
          if(set.has(key))continue;
          if(!tags.has(key))tags.set(key,{key,field,label,items:[]});
          tags.get(key).items.push(song);
          set.add(key);
        }
      }
      keys.set(song.id,set);
    }
    function station(key='mix'){
      const tag=tags.get(key);
      const seed=key.startsWith('song:')?index.get(key.slice(5)):null;
      if(!tag&&!seed)key='mix';
      const pool=tag?.items.length>=2?tag.items:songs;
      // A tag with just one recording is a seed, never an accidental one-song loop.
      const anchor=seed||(tag?.items.length===1?tag.items[0]:null);
      const label=seed?seed.title+' Radio':tag?tag.label+' Radio':'Artist mix';
      function mix(recent=[]){
        const {played=[],favorites=[]}=taste()||{};
        const affinity=new Map();
        function learn(song,weight){
          if(!song)return;
          for(const name of keys.get(song.id))affinity.set(name,(affinity.get(name)||0)+weight);
        }
        for(const id of played.slice(0,12))learn(index.get(id),1);
        for(const id of favorites.slice(0,24))learn(index.get(id),2);
        const avoid=new Set(recent.slice(-Math.min(4,Math.floor(pool.length/2))).map(t=>t.id));
        const ranked=pool.map(t=>{
          let score=Math.random()*3;
          for(const name of keys.get(t.id)){
            if(anchor&&keys.get(anchor.id).has(name))score+=5;
            score+=Math.min(2,(affinity.get(name)||0)*.45);
          }
          if(anchor?.releaseId&&t.releaseId===anchor.releaseId)score+=1.5;
          if(favorites.includes(t.id))score+=1;
          if(played.slice(0,4).includes(t.id))score-=2;
          if(!recent.length&&anchor===t)score=1000;
          if(avoid.has(t.id))score-=1000;
          return {t,score};
        }).sort((a,b)=>b.score-a.score);
        return ranked.map(row=>row.t);
      }
      return {key,label,anchor,pool,mix};
    }
    return {station,tags:[...tags.values()].sort((a,b)=>a.label.localeCompare(b.label))};
  }
  window.SFStreamRadio={create};
})();
