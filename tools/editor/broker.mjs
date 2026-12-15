// Only relay invalidation hints. Content and authorization stay with PHP.
import {WebSocketServer, WebSocket} from 'ws';
import {pathToFileURL} from 'node:url';

export function listen(port, origin) {
    const server = new WebSocketServer({host:'127.0.0.1',port,maxPayload:80,
        verifyClient: info => !!origin && info.origin === origin});
    server.on('connection',socket=>{
        let channel, last = 0;
        socket.on('message',data=>{
            if (!channel && /^[a-f0-9]{64}$/.test(String(data))) {
                channel = socket.channel = String(data);
                return;
            }
            if (!channel || String(data) !== 'refresh') return socket.close(1008);
            if (Date.now()-last < 100) return;
            last = Date.now();
            for (const peer of server.clients) {
                if (peer !== socket && peer.channel === channel && peer.readyState === WebSocket.OPEN && !peer.bufferedAmount) peer.send('refresh');
            }
        });
    });
    return server;
}
if (import.meta.url === pathToFileURL(process.argv[1]).href) {
    if (!process.env.EDITOR_ORIGIN) throw Error('Set EDITOR_ORIGIN to the application origin.');
    listen(Number(process.env.PORT || 8787),process.env.EDITOR_ORIGIN);
}
