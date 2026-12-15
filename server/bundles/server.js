const args = require('./args');
const https = require('https');
const http = require('http');
const fs = require('fs');
require('dotenv').config();

/**
 * Requests that are not handled by socket.io (socket.io handles its own path, incl. CORS)
 */
const requestHandler = (req, res) => {
    res.setHeader('Access-Control-Allow-Origin', args.allowedOrigins);
    res.setHeader('Access-Control-Allow-Methods', args.allowedMethods);

    if (req.method === 'OPTIONS') {
        res.writeHead(204, {
            'Access-Control-Max-Age': 86400
        });
    } else {
        res.writeHead(404);
    }
    res.end();
};

let server;
if (args.ssl) {
    const ssl = JSON.parse(args.ssl);
    server = https.createServer({
        key: fs.readFileSync(ssl.key),
        cert: fs.readFileSync(ssl.cert)
    }, requestHandler);
} else {
    server = http.createServer(requestHandler);
}

module.exports = server;
