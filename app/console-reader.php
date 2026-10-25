<?php
// Backend-only, bounded WebSocket reader. No token or socket URL is returned to the browser.
function panel_console(string $server): array {
    $details = panel_request('GET', '/websocket', null, $server)['data'] ?? [];
    $url = parse_url($details['socket'] ?? '');
    $panel = parse_url(panel_base_url(config()['panel']));
    if (!in_array($url['scheme'] ?? '', ['ws', 'wss'], true) || ($url['host'] ?? '') !== ($panel['host'] ?? '') || isset($url['user']) || isset($url['pass'])) throw new RuntimeException('Console endpoint is not trusted.');
    $tls = $url['scheme'] === 'wss'; $port = $url['port'] ?? ($tls ? 443 : 80);
    $ctx = stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$url['host']]]);
    $socket = @stream_socket_client(($tls ? 'tls' : 'tcp') . '://' . $url['host'] . ':' . $port, $errno, $error, 3, STREAM_CLIENT_CONNECT, $ctx);
    if (!$socket) throw new RuntimeException('Console connection unavailable from this hosting server.');
    try {
        stream_set_timeout($socket, 3);
        $key = base64_encode(random_bytes(16));
        $path = ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        $origin = $panel['scheme'] . '://' . $panel['host'] . (isset($panel['port']) ? ':' . $panel['port'] : '');
        $request = "GET $path HTTP/1.1\r\nHost: {$url['host']}:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nOrigin: $origin\r\n\r\n";
        fwrite($socket, $request);
        $headers = ''; while (!str_ends_with($headers, "\r\n\r\n") && strlen($headers) < 16384) { $byte = fread($socket, 1); if ($byte === false || $byte === '') throw new RuntimeException('Console handshake failed.'); $headers .= $byte; }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('~^HTTP/1\.[01] 101\b~', $headers) || !preg_match('/Sec-WebSocket-Accept:\s*' . preg_quote($accept, '/') . '\s*\r\n/i', $headers)) throw new RuntimeException('Console handshake rejected.');
        $send = function (string $payload, int $opcode = 1) use ($socket): void {
            $mask = random_bytes(4); $length = strlen($payload);
            $frame = chr(0x80 | $opcode) . ($length < 126 ? chr(0x80 | $length) : chr(0x80 | 126) . pack('n', $length)) . $mask;
            for ($i=0; $i<$length; $i++) $frame .= $payload[$i] ^ $mask[$i % 4];
            $written = 0; while ($written < strlen($frame)) { $n = fwrite($socket, substr($frame, $written)); if (!$n) throw new RuntimeException('Console send failed.'); $written += $n; }
        };
        $send(json_encode(['event'=>'auth','args'=>[$details['token']]], JSON_THROW_ON_ERROR));
        stream_set_blocking($socket, false);
        $end = microtime(true) + 2.5; $buffer = ''; $lines=[]; $fragment=''; $authenticated=false;
        while (microtime(true) < $end && count($lines) < 250) {
            $read=[$socket];$write=null;$except=null;
            if (@stream_select($read,$write,$except,0,100000) === false) break;
            if ($read) { $chunk=fread($socket,65536); if ($chunk === '' && feof($socket)) break; $buffer.=$chunk; }
            if (strlen($buffer)>1048576) throw new RuntimeException('Console output exceeded its limit.');
            while (strlen($buffer)>=2) {
                $first=ord($buffer[0]);$second=ord($buffer[1]);$length=$second&127;$offset=2;
                if ($length===126) { if(strlen($buffer)<4) break; $length=unpack('n',substr($buffer,2,2))[1];$offset=4; }
                elseif ($length===127) { if(strlen($buffer)<10) break; $parts=unpack('Nhigh/Nlow',substr($buffer,2,8)); if($parts['high'] || $parts['low']>1048576) throw new RuntimeException('Console frame too large.'); $length=$parts['low'];$offset=10; }
                if ($second&128) throw new RuntimeException('Unexpected masked console frame.');
                if(strlen($buffer)<$offset+$length) break;
                $payload=substr($buffer,$offset,$length);$buffer=substr($buffer,$offset+$length);$opcode=$first&15;
                if($opcode===8) break 2;
                if($opcode===9) {$send($payload,10);continue;}
                if($opcode!==0 && $opcode!==1) continue;
                $fragment.=$payload; if(strlen($fragment)>1048576) throw new RuntimeException('Console message too large.');
                if(!($first&128)) continue;
                $message=json_decode($fragment,true);$fragment='';
                if(($message['event']??'')==='auth success') {$authenticated=true;$send('{"event":"send logs","args":[]}');}
                if(in_array($message['event']??'', ['auth error','jwt error'],true)) throw new RuntimeException('Console authorization failed.');
                if(($message['event']??'')==='console output') foreach(($message['args']??[]) as $line) {
                    $line=preg_replace('/\x1b\][^\x07]*(?:\x07|\x1b\\\\)/','',(string)$line);
                    $line=preg_replace('/\x1b(?:\[[0-?]*[ -\/]*[@-~]|[()][A-Z0-9]|[@-_])/','',$line);
                    $lines[]=substr(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/','',$line),0,4096);
                }
            }
        }
        if (!$authenticated) throw new RuntimeException('Console authentication timed out.');
        return array_slice($lines,-150);
    } finally { fclose($socket); }
}
