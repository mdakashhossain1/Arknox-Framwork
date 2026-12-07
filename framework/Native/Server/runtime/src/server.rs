use std::collections::HashMap;
use std::convert::Infallible;
use std::net::{SocketAddr, ToSocketAddrs};
use std::sync::Arc;

use bytes::Bytes;
use http_body_util::combinators::BoxBody;
use http_body_util::{BodyExt, Empty, Full};
use hyper::body::Incoming;
use hyper::header::{HeaderValue, CACHE_CONTROL, CONTENT_TYPE, COOKIE, HOST, SET_COOKIE, USER_AGENT};
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper::{Method, Request, Response, StatusCode};
use hyper_util::client::legacy::connect::HttpConnector;
use hyper_util::client::legacy::Client;
use hyper_util::rt::{TokioExecutor, TokioIo};
use tokio::net::TcpListener;

use crate::config::Config;
use crate::crypt::Encrypter;
use crate::session::{self, RequestInfo, Started};
use crate::{db, Result, State};

#[global_allocator]
static GLOBAL: mimalloc::MiMalloc = mimalloc::MiMalloc;

type Body = BoxBody<Bytes, hyper::Error>;
pub type Handler = fn(&mut Ctx<'_>) -> Result<Reply>;

#[derive(Clone, Copy, PartialEq)]
pub enum Kind {
    Web,
    Api,
}

struct Route {
    kind: Kind,
    name: Option<&'static str>,
    handler: Handler,
}

#[derive(Default)]
pub struct Router {
    get: HashMap<String, Route>,
}

impl Router {
    pub fn get(&mut self, path: &str, kind: Kind, name: Option<&'static str>, handler: Handler) {
        self.get.insert(normalize(path), Route { kind, name, handler });
    }
}

pub struct Ctx<'a> {
    pub path: &'a str,
    pub query: Option<&'a str>,
    csrf_token: &'a str,
}

impl Ctx<'_> {
    pub fn csrf_token(&self) -> &str {
        self.csrf_token
    }
}

pub struct Reply {
    pub status: u16,
    pub content_type: &'static str,
    pub body: Bytes,
}

impl Reply {
    pub fn json(body: Vec<u8>) -> Self {
        Reply { status: 200, content_type: "application/json", body: Bytes::from(body) }
    }

    pub fn json_static(body: &'static [u8]) -> Self {
        Reply { status: 200, content_type: "application/json", body: Bytes::from_static(body) }
    }

    pub fn html(body: Vec<u8>) -> Self {
        Reply { status: 200, content_type: "text/html; charset=utf-8", body: Bytes::from(body) }
    }
}

struct Server {
    state: State,
    router: Router,
    upstream: Option<(String, Client<HttpConnector, Incoming>)>,
}

pub fn run(register: fn(&mut Router)) {
    if let Err(error) = start(register) {
        eprintln!("arknox native server: {error}");
        std::process::exit(1);
    }
}

fn start(register: fn(&mut Router)) -> Result<()> {
    let path = std::env::args().nth(1).or_else(|| std::env::var("ARKNOX_NATIVE_CONFIG").ok()).ok_or("usage: arknox-server <config.json>")?;
    let config = Config::from_json(&std::fs::read_to_string(path)?)?;

    if let Some(database) = &config.database {
        db::configure(database.clone(), config.synchronous.clone(), config.busy_timeout);
    }

    let mut router = Router::default();
    register(&mut router);

    let upstream = config.upstream.clone().map(|address| {
        let mut connector = HttpConnector::new();
        connector.set_nodelay(true);
        (address, Client::builder(TokioExecutor::new()).pool_max_idle_per_host(256).build(connector))
    });

    let encrypter = Encrypter::new(config.key.clone(), config.previous_keys.clone());
    let address = (config.host.as_str(), config.port).to_socket_addrs()?.next().ok_or("invalid host")?;
    let server = Arc::new(Server { state: State { config, encrypter }, router, upstream });

    tokio::runtime::Builder::new_multi_thread().enable_all().build()?.block_on(serve(server, address))
}

async fn serve(server: Arc<Server>, address: SocketAddr) -> Result<()> {
    let listener = TcpListener::from_std(bind(address)?)?;
    println!(
        "Arknox native server running on [http://{}] with {} native route(s){}.",
        address,
        server.router.get.len(),
        server.upstream.as_ref().map_or(String::new(), |(u, _)| format!(", other routes served by PHP on {u}"))
    );

    loop {
        let (stream, peer) = listener.accept().await?;
        let _ = stream.set_nodelay(true);
        let server = server.clone();

        tokio::spawn(async move {
            let service = service_fn(move |request| {
                let server = server.clone();
                async move { Ok::<_, Infallible>(handle(&server, request, peer).await) }
            });
            let _ = http1::Builder::new().keep_alive(true).serve_connection(TokioIo::new(stream), service).await;
        });
    }
}

fn bind(address: SocketAddr) -> Result<std::net::TcpListener> {
    let socket = socket2::Socket::new(socket2::Domain::for_address(address), socket2::Type::STREAM, None)?;
    socket.set_reuse_address(true)?;
    #[cfg(unix)]
    socket.set_reuse_port(true)?;
    socket.set_nonblocking(true)?;
    socket.bind(&address.into())?;
    socket.listen(1024)?;
    Ok(socket.into())
}

async fn handle(server: &Server, request: Request<Incoming>, peer: SocketAddr) -> Response<Body> {
    let method = request.method().clone();

    let down = server.state.config.down_file.as_deref().is_some_and(|file| std::path::Path::new(file).exists());

    if !down && (method == Method::GET || method == Method::HEAD) {
        if let Some(route) = server.router.get.get(&normalize(request.uri().path())) {
            match native(server, &request, route, peer) {
                Ok(Some((response, writes))) => match db::write(writes).await {
                    Ok(()) => return response,
                    Err(error) => {
                        eprintln!("arknox native server: {} {}: {error}", method, request.uri().path());
                        return plain(StatusCode::INTERNAL_SERVER_ERROR, "Server Error");
                    }
                },
                Ok(None) => {}
                Err(error) => {
                    eprintln!("arknox native server: {} {}: {error}", method, request.uri().path());
                    return plain(StatusCode::INTERNAL_SERVER_ERROR, "Server Error");
                }
            }
        }
    }

    proxy(server, request, peer).await
}

fn native(server: &Server, request: &Request<Incoming>, route: &Route, peer: SocketAddr) -> Result<Option<(Response<Body>, Vec<db::Write>)>> {
    let state = &server.state;
    let head = request.method() == Method::HEAD;
    let path = request.uri().path();
    let query = request.uri().query().filter(|q| !q.is_empty());

    if route.kind == Kind::Api {
        let reply = (route.handler)(&mut Ctx { path, query, csrf_token: "" })?;
        return Ok(Some((build(reply, Vec::new(), &[], head), Vec::new())));
    }

    let cookie_header: String = request.headers().get_all(COOKIE).iter().filter_map(|v| v.to_str().ok()).collect::<Vec<_>>().join("; ");
    let cookies = parse_cookies(&cookie_header);

    let session = match session::start(state, &cookies)? {
        Started::Ready(session) => session,
        Started::NeedsPhp => return Ok(None),
    };

    let reply = (route.handler)(&mut Ctx { path, query, csrf_token: session.token() })?;

    let host = request.headers().get(HOST).and_then(|h| h.to_str().ok()).unwrap_or("localhost");
    let ip = peer.ip().to_string();
    let user_agent = request.headers().get(USER_AGENT).and_then(|h| h.to_str().ok()).unwrap_or("");

    let info = RequestInfo {
        method_is_get: !head,
        full_url: full_url("http", host, path, query),
        route_name: route.name,
        ip: &ip,
        user_agent,
        secure: false,
    };
    let (set_cookies, writes) = session::finish(state, session, &info)?;

    Ok(Some((build(reply, set_cookies, &state.config.headers, head), writes)))
}

fn build(reply: Reply, cookies: Vec<String>, security_headers: &[(String, String)], head: bool) -> Response<Body> {
    let mut response = Response::new(if head { empty() } else { Full::new(reply.body).map_err(|never| match never {}).boxed() });
    *response.status_mut() = StatusCode::from_u16(reply.status).unwrap_or(StatusCode::OK);

    let headers = response.headers_mut();
    headers.insert(CONTENT_TYPE, HeaderValue::from_static(reply.content_type));
    headers.insert(CACHE_CONTROL, HeaderValue::from_static("no-cache, private"));
    for (name, value) in security_headers {
        if let (Ok(name), Ok(value)) = (hyper::header::HeaderName::from_bytes(name.as_bytes()), HeaderValue::from_str(value)) {
            headers.insert(name, value);
        }
    }
    for cookie in cookies {
        if let Ok(value) = HeaderValue::from_str(&cookie) {
            headers.append(SET_COOKIE, value);
        }
    }
    response
}

async fn proxy(server: &Server, request: Request<Incoming>, peer: SocketAddr) -> Response<Body> {
    let Some((upstream, client)) = &server.upstream else {
        return plain(StatusCode::NOT_FOUND, "Not Found");
    };

    let (mut parts, body) = request.into_parts();
    let path_and_query = parts.uri.path_and_query().map_or("/", |pq| pq.as_str());
    let Ok(uri) = format!("http://{upstream}{path_and_query}").parse() else {
        return plain(StatusCode::BAD_REQUEST, "Bad Request");
    };
    parts.uri = uri;
    if let Ok(value) = HeaderValue::from_str(&peer.ip().to_string()) {
        parts.headers.insert("x-forwarded-for", value);
    }

    match client.request(Request::from_parts(parts, body)).await {
        Ok(response) => response.map(|body| body.boxed()),
        Err(error) => {
            eprintln!("arknox native server: PHP upstream {upstream}: {error}");
            plain(StatusCode::BAD_GATEWAY, "Bad Gateway")
        }
    }
}

fn plain(status: StatusCode, text: &'static str) -> Response<Body> {
    let mut response = Response::new(Full::new(Bytes::from_static(text.as_bytes())).map_err(|never| match never {}).boxed());
    *response.status_mut() = status;
    response.headers_mut().insert(CONTENT_TYPE, HeaderValue::from_static("text/html; charset=utf-8"));
    response
}

fn empty() -> Body {
    Empty::<Bytes>::new().map_err(|never| match never {}).boxed()
}

fn normalize(path: &str) -> String {
    let trimmed = path.trim_matches('/');
    format!("/{trimmed}")
}

fn parse_cookies(header: &str) -> Vec<(&str, &str)> {
    header
        .split(';')
        .filter_map(|pair| {
            let (name, value) = pair.trim().split_once('=')?;
            Some((name.trim(), value.trim()))
        })
        .collect()
}

fn full_url(scheme: &str, host: &str, path: &str, query: Option<&str>) -> String {
    let url = format!("{scheme}://{host}{}", path.trim_end_matches('/'));
    let Some(query) = query else {
        return url;
    };

    let mut parts: Vec<&str> = query.split('&').filter(|p| !p.is_empty()).collect();
    parts.sort_by_key(|part| part.split('=').next().unwrap_or(""));
    let question = if path == "/" { "/?" } else { "?" };

    format!("{url}{question}{}", parts.join("&"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn builds_laravel_full_urls() {
        assert_eq!(full_url("http", "a.test", "/", None), "http://a.test");
        assert_eq!(full_url("http", "a.test", "/x/", Some("b=2&a=1")), "http://a.test/x?a=1&b=2");
    }
}
