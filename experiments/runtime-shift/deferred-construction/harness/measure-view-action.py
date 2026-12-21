import json, random, statistics, time, urllib.request
ports={'base':18286,'closure':18287,'proxy':18288}
def req(variant):
    url=f"http://127.0.0.1:{ports[variant]}/benchmark/index/view"
    with urllib.request.urlopen(url, timeout=5) as r:
        body=r.read()
        if r.status != 200 or body != b'ok':
            raise RuntimeError((variant,r.status,body[:100]))
        return json.loads(r.headers['X-Kaly-Profile'])
variants=list(ports)
for _ in range(100):
    for v in variants:
        req(v)
random.seed(20261221)
batches=[]
for batch in range(3):
    samples={v:[] for v in variants}
    orders=[]
    for i in range(100):
        order=variants[:]
        random.shuffle(order)
        orders.append(tuple(order))
        for v in order:
            samples[v].append(req(v))
    batches.append({'samples':samples,'orders':orders})
    time.sleep(0.2)
keys=['autoload','construct','boot','bootCpu','request','handle','cpu','classesAfterBoot','memoryAfterBootKb']
summary={}
flat={v:[x for b in batches for x in b['samples'][v]] for v in ports}
for k in keys:
    summary[k]={v:statistics.median(x[k] for x in flat[v]) for v in variants}
    for v in ('closure','proxy'):
        summary[k][v+'-base']=summary[k][v]-summary[k]['base']
    summary[k]['proxy-closure']=summary[k]['proxy']-summary[k]['closure']
# paired round deltas: samples share round index despite randomized order
pairs={}
for cmpname,left,right in [('closure-base','closure','base'),('proxy-base','proxy','base'),('proxy-closure','proxy','closure')]:
    pairs[cmpname]={}
    for k in keys:
        xs=[]
        for b in batches:
            for i in range(100):
                xs.append(b['samples'][left][i][k]-b['samples'][right][i][k])
        pairs[cmpname][k]={'median':statistics.median(xs),'p10':statistics.quantiles(xs,n=10)[0],'p90':statistics.quantiles(xs,n=10)[8]}
summary['paired']=pairs
# batch medians for robustness
summary['batch_medians']={}
for k in ('boot','bootCpu','cpu'):
    rows=[]
    for b in batches:
        row={v:statistics.median(x[k] for x in b['samples'][v]) for v in variants}
        row['closure-base']=row['closure']-row['base']
        row['proxy-base']=row['proxy']-row['base']
        row['proxy-closure']=row['proxy']-row['closure']
        rows.append(row)
    summary['batch_medians'][k]=rows
summary['meta']={'php':'8.6.1','assertions':'-1','opcache':'enabled','jit':'off','workers_per_variant':1,'rounds':300,'cpuset_cpus':'6','container_image':'heavy-world-php86-real-site:1','mode':'randomized alternating separate php-fpm containers','date':time.strftime('%Y-%m-%d %H:%M:%S %Z')}
out={'summary':summary,'batches':batches}
open('/tmp/kaly-lazy-object-view-spike.json','w').write(json.dumps(out,indent=2))
print(json.dumps(summary,indent=2))
