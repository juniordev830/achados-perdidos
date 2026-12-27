"""Exercise private reports over real loopback HTTP and persistent file throttling."""
import contextlib, http.client, json, os, pathlib, secrets, socket, subprocess, tempfile, time
laravel=pathlib.Path(__file__).resolve().parents[1]
token=secrets.token_hex(32)
wrong=secrets.token_hex(32)
body={"catalogo":{"itens":[{"id":"test-1","objeto":"Objeto ficticio","categoria":"objetos","encontrado_em":"2026-12-24","status":"pendente","historico":[{"evento":"encontrado","data":"2026-12-24"}],"return_reference":"PRIVATE_RETURN_SENTINEL","cpf":"PRIVATE_CPF_SENTINEL"}]},"data_referencia":"2026-12-24"}
raw=json.dumps(body).encode()
malformed=json.loads(raw); malformed['catalogo']['itens'][0]['historico']={'0':malformed['catalogo']['itens'][0]['historico'][0]}
malformed_raw=json.dumps(malformed).encode()
checks=0

def test_request(port, path, status, method='POST', data=raw, auth=(token,), headers=(), report=True):
    global checks
    conn=http.client.HTTPConnection('127.0.0.1',port,timeout=5)
    try:
        conn.putrequest(method,path)
        conn.putheader('Accept','application/json')
        conn.putheader('Content-Type','application/json')
        conn.putheader('Content-Length',str(len(data)))
        for value in auth: conn.putheader('Authorization','Bearer '+value)
        for k,v in headers: conn.putheader(k,v)
        conn.endheaders(data)
        resp=conn.getresponse()
        actual=resp.status
        cache=resp.getheader('Cache-Control','')
        response=resp.read()
        assert actual==status,(path,actual,status)
        if report: assert 'no-store' in cache and 'private' in cache,(path,cache)
        assert b'PRIVATE_RETURN_SENTINEL' not in response and b'PRIVATE_CPF_SENTINEL' not in response
        checks+=1
        return json.loads(response) if response and resp.getheader('Content-Type','').startswith('application/json') else None
    finally: conn.close()

@contextlib.contextmanager
def server(storage,log):
    with socket.socket() as sock: sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
    env={k:v for k,v in os.environ.items() if k in ['PATH','LD_LIBRARY_PATH','PHPRC','LANG','LC_ALL']}
    env.update(APP_DEBUG='false',APP_ENV='local',APP_URL=f'http://127.0.0.1:{port}',CACHE_STORE='file',SESSION_DRIVER='array',LOG_CHANNEL='stderr',REPORTS_API_TOKEN=token,LARAVEL_STORAGE_PATH=str(storage))
    for p in ['framework/cache/data','framework/sessions','framework/views','logs']: (storage/p).mkdir(parents=True,exist_ok=True)
    with log.open('ab') as out:
        # Laravel resolves LARAVEL_STORAGE_PATH from $_ENV/$_SERVER. PHP's
        # web SAPI with the common GPCS setting can omit environment variables
        # from both, silently sharing the checkout's cache between servers.
        # Set E explicitly on the fixture server; do not alter real app config.
        proc=subprocess.Popen([os.environ.get('PHP','php'),'-d','variables_order=EGPCS','-S',f'127.0.0.1:{port}','-t',str(laravel/'public'),str(laravel/'public/index.php')],cwd=laravel,env=env,stdout=out,stderr=out)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=0.2): break
                except OSError: time.sleep(0.1)
            else: raise RuntimeError('server did not start')
            assert proc.poll() is None
            yield port
            # A shared checkout cache could invalidate both isolation and restart
            # checks. Verify that the fixture actually exercised its own store.
            assert any(p.is_file() for p in (storage/'framework/cache/data').rglob('*')), 'fixture file cache was not used'
        finally:
            proc.terminate()
            try: proc.wait(timeout=3)
            except subprocess.TimeoutExpired: proc.kill(); proc.wait()

with tempfile.TemporaryDirectory() as td:
    root=pathlib.Path(td)
    log=root/'http.log'
    with server(root/'private-storage',log) as port:
        test_request(port,'/up',200,method='GET',data=b'',auth=[],report=False)
        for route in ['/api/relatorios/consulta','/api/relatorios/resumo']:
            output=test_request(port,route,200)
            assert output['total']==1
            test_request(port,route,422,data=malformed_raw)
            duplicate=b'{"catalogo":null,'+raw[1:]
            error=test_request(port,route,422,data=duplicate)
            assert error == {'erro':'Catalog contains duplicate JSON members'}
            duplicate_nested=raw.replace(b'"status": "pendente"',b'"status":"devolvido","status":"pendente"')
            error=test_request(port,route,422,data=duplicate_nested)
            assert error == {'erro':'Catalog contains duplicate JSON members'}
            test_request(port,route,401,auth=[])
            test_request(port,route,401,auth=[wrong])
            test_request(port,route,401,auth=[token,token])
            test_request(port,route,403,headers=[('X-Forwarded-Proto','https')])
            test_request(port,route,403,headers=[('X-Forwarded-Host','example.test')])
        historical=json.loads(raw)
        historical['data_referencia']='2026-12-23'
        output=test_request(port,'/api/relatorios/resumo',200,data=json.dumps(historical).encode())
        assert output['total']==0 and output['pendentes']==0 and output['devolvidos']==0
        assert output['encontrados_no_futuro']==1 and output['por_mes']==[]
        test_request(port,'/api/items',404,data=b'{}',report=False)
        test_request(port,'/api/items/1/return',404,data=b'{}',report=False)
        test_request(port,'/api/relatorios/consulta',413,data=b' '*2000001)
        test_request(port,'/api/relatorios/resumo',405,method='GET',data=b'')
    with server(root/'throttle-storage',log) as port:
        for i in range(60): test_request(port,'/api/relatorios/consulta',200,data=b'{"catalogo":{"itens":[]}}')
        test_request(port,'/api/relatorios/resumo',429,data=b'{"catalogo":{"itens":[]},"data_referencia":"2026-12-24"}')
        test_request(port,'/up',200,method='GET',data=b'',auth=[],report=False)
    with server(root/'throttle-storage',log) as port:
        test_request(port,'/api/relatorios/consulta',429,data=b'{"catalogo":{"itens":[]}}')
    data=log.read_bytes()
    assert token.encode() not in data and wrong.encode() not in data and b'PRIVATE_RETURN_SENTINEL' not in data and b'PRIVATE_CPF_SENTINEL' not in data
print(f'HTTP loopback: {checks} respostas verificadas, token e marcadores privados ausentes dos logs, contador persistido após restart com cache file')
