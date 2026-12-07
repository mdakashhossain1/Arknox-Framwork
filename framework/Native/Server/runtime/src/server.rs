use std::convert::Infallible;
use std::net::{SocketAddr, ToSocketAddrs};
use std::rc::Rc;
use std::sync::Arc;

use bytes::Bytes;
use http_body_util::combinators::BoxBody;
use http_body_util::{BodyExt, Empty, Full};
use hyper::body::Incoming;
use hyper::header::{HeaderValue, CACHE_CONTROL, CONTENT_LENGTH, CONTENT_TYPE, COOKIE, HOST, SET_COOKIE, TRANSFER_ENCODING, USER_AGENT};
use hyper::server::conn::http1;
use hyper::service::service_fn;
use hyper::{Method, Request, Response, StatusCode};
use hyper_util::client::legacy::connect::HttpConnector;
use hyper_util::client::legacy::Client;
use hyper_util::rt::{TokioExecutor, TokioIo};
use tokio::net::TcpListener;

use crate::config::Config;
use crate::crypt::Encrypter;
use crate::request;
use crate::session::{self, RequestInfo, Started};
use crate::value::{fallback, json_encode, to_str, Arr, Fallback, Key, V};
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

#[derive(Clone, Copy, PartialEq)]
pub enum Constraint {
    Any,
    Digits,
    Alpha,
    AlphaNum,
}

enum Segment {
    Literal(String),
    Param(Constraint),
    /// A PHP route segment whose matching is not modelled; it may also span the rest of the path.
    Rest,
}

struct Route {
    methods: Vec<Method>,
    segments: Vec<Segment>,
    kind: Kind,
    name: Option<&'static str>,
    cors: bool,
    handler: Option<Handler>,
}

#[derive(Default)]
pub struct Router {
    routes: Vec<Route>,
}

fn parse_segments(uri: &str, constraints: &[(&str, Constraint)], native: bool) -> Vec<Segment> {
    uri.trim_matches('/')
        .split('/')
        .filter(|s| !s.is_empty())
        .map(|segment| {
            let Some(name) = segment.strip_prefix('{').and_then(|s| s.strip_suffix('}')) else {
                return if segment.contains('{') { Segment::Rest } else { Segment::Literal(segment.to_string()) };
            };
            if name.ends_with('?') || name.contains('{') {
                return Segment::Rest;
            }
            match constraints.iter().find(|(n, _)| *n == name) {
                Some((_, c)) if native => Segment::Param(*c),
                Some(_) => Segment::Rest,
                None => Segment::Param(Constraint::Any),
            }
        })
        .collect()
}

fn methods(list: &[&str]) -> Vec<Method> {
    list.iter().filter_map(|m| Method::from_bytes(m.as_bytes()).ok()).collect()
}

impl Router {
    pub fn get(&mut self, path: &str, kind: Kind, name: Option<&'static str>, handler: Handler) {
        self.native(&["GET", "HEAD"], path, &[], kind, name, false, handler);
    }

    #[allow(clippy::too_many_arguments)]
    pub fn native(&mut self, methods_list: &[&str], uri: &str, constraints: &[(&str, Constraint)], kind: Kind, name: Option<&'static str>, cors: bool, handler: Handler) {
        self.routes.push(Route { methods: methods(methods_list), segments: parse_segments(uri, constraints, true), kind, name, cors, handler: Some(handler) });
    }

    /// A route served by PHP. It is still matched in order, so that an earlier PHP route wins.
    pub fn php(&mut self, methods_list: &[&str], uri: &str, constrained: &[&str]) {
        let constraints: Vec<(&str, Constraint)> = constrained.iter().map(|n| (*n, Constraint::Any)).collect();
        self.routes.push(Route { methods: methods(methods_list), segments: parse_segments(uri, &constraints, false), kind: Kind::Web, name: None, cors: false, handler: None });
    }

    pub fn native_count(&self) -> usize {
        self.routes.iter().filter(|r| r.handler.is_some()).count()
    }

    fn find(&self, method: &Method, path: &str) -> Option<(&Route, Vec<String>)> {
        let parts: Vec<&str> = path.trim_end_matches('/').trim_start_matches('/').split('/').filter(|s| !s.is_empty()).collect();
        for route in self.routes.iter().filter(|r| r.methods.contains(method)) {
            if let Some(params) = matches(&route.segments, &parts) {
                return Some((route, params));
            }
        }
        None
    }
}

fn matches(segments: &[Segment], parts: &[&str]) -> Option<Vec<String>> {
    let mut params = Vec::new();
    for (i, segment) in segments.iter().enumerate() {
        match segment {
            Segment::Rest => return Some(params),
            Segment::Literal(text) => {
                if parts.get(i)? != text {
                    return None;
                }
            }
            Segment::Param(constraint) => {
                let part = parts.get(i)?;
                let ok = match constraint {
                    Constraint::Any => true,
                    Constraint::Digits => part.bytes().all(|c| c.is_ascii_digit()),
                    Constraint::Alpha => part.bytes().all(|c| c.is_ascii_alphabetic()),
                    Constraint::AlphaNum => part.bytes().all(|c| c.is_ascii_alphanumeric()),
                };
                if !ok {
                    return None;
                }
                params.push(part.to_string());
            }
        }
    }
    (segments.len() == parts.len()).then_some(params)
}

pub struct Ctx<'a> {
    pub path: &'a str,
    pub query: Option<&'a str>,
    csrf_token: &'a str,
    params: &'a [String],
    content_type: Option<&'a str>,
    body: &'a [u8],
    expects_json: bool,
    debug: bool,
    wrote: bool,
    query_cache: Option<Rc<Arr>>,
    json_cache: Option<Option<Arr>>,
}

impl Ctx<'_> {
    pub fn csrf_token(&self) -> &str {
        self.csrf_token
    }

    pub fn param(&self, index: usize) -> &str {
        &self.params[index]
    }

    pub fn query_params(&mut self) -> Result<Rc<Arr>> {
        if self.query_cache.is_none() {
            self.query_cache = Some(Rc::new(request::query(self.query)?));
        }
        Ok(self.query_cache.clone().expect("cached"))
    }

    /// `$request->query($key, $default)`.
    pub fn query_value(&mut self, key: &V, default: V) -> Result<V> {
        Ok(self.query_params()?.get(&Key::of(key)?).cloned().unwrap_or(default))
    }

    /// `$request->all()`.
    pub fn all(&mut self) -> Result<V> {
        if self.json_cache.is_none() {
            self.json_cache = Some(request::json_body(self.content_type, self.body)?);
        }
        let query = self.query_params()?;
        Ok(request::all(self.json_cache.as_ref().expect("cached").as_ref(), &query))
    }

    /// `$request->input($key, $default)`.
    /// The 422 response of a failed `$request->validate()`, with the messages and the
    /// "(and N more errors)" suffixes Laravel's translator produced at build time.
    pub fn invalid(&self, failures: &[(usize, usize)], fields: &[&str], messages: &[&[&str]], more: &[&str]) -> Result<Reply> {
        if !self.expects_json || failures.is_empty() {
            return fallback("validation errors for a request that does not expect JSON");
        }
        let mut errors = Arr::new();
        for &(field, rule) in failures {
            errors.entry(Key::str(fields[field])).arr_mut()?.push(V::str(messages[field][rule]))?;
        }
        let (field, rule) = failures[0];
        let mut message = messages[field][rule].to_string();
        if failures.len() > 1 {
            message.push(' ');
            match more.get(failures.len() - 2) {
                Some(suffix) => message.push_str(suffix),
                None => return fallback("more validation errors than rules"),
            }
        }
        let mut body = Arr::with_capacity(2);
        body.insert(Key::str("message"), V::str(&message));
        body.insert(Key::str("errors"), V::arr(errors));
        Reply::json_value(&V::arr(body), 422)
    }

    /// The handler's JSON for a ModelNotFoundException, pretty-printed with unescaped slashes.
    pub fn model_missing(&self, prefix: &str, id: &str, page: Option<&'static [u8]>) -> Result<Reply> {
        if !self.debug && !self.expects_json {
            if let Some(page) = page {
                return Ok(Reply { status: 404, content_type: Some("text/html; charset=utf-8"), body: Bytes::from_static(page) });
            }
        }
        if self.debug || !self.expects_json || !id.bytes().all(|b| (0x20..0x7f).contains(&b) && b != b'"' && b != b'\\') {
            return fallback("model not found");
        }
        let mut body = Vec::with_capacity(prefix.len() + id.len() + 24);
        body.extend_from_slice(b"{\n    \"message\": \"");
        body.extend_from_slice(prefix.as_bytes());
        body.extend_from_slice(id.as_bytes());
        body.extend_from_slice(b"\"\n}");
        Ok(Reply { status: 404, content_type: Some("application/json"), body: Bytes::from(body) })
    }

    pub fn input(&mut self, key: &V, default: V) -> Result<V> {
        Ok(self.all()?.as_arr()?.get(&Key::of(key)?).cloned().unwrap_or(default))
    }

    pub fn write(&mut self, batch: Vec<db::Write>) -> Result<Vec<(i64, i64)>> {
        self.wrote = true;
        db::write_now(batch)
    }
}

pub struct Reply {
    pub status: u16,
    pub content_type: Option<&'static str>,
    pub body: Bytes,
}

impl Reply {
    pub fn json(body: Vec<u8>) -> Self {
        Reply { status: 200, content_type: Some("application/json"), body: Bytes::from(body) }
    }

    pub fn json_static(body: &'static [u8]) -> Self {
        Reply { status: 200, content_type: Some("application/json"), body: Bytes::from_static(body) }
    }

    pub fn html(body: Vec<u8>) -> Self {
        Reply { status: 200, content_type: Some("text/html; charset=utf-8"), body: Bytes::from(body) }
    }

    /// Laravel's conversion of a route's return value into a response.
    pub fn value(value: &V, status: u16) -> Result<Self> {
        match value {
            V::Arr(_) | V::Obj(_) => {
                let mut out = Vec::with_capacity(256);
                json_encode(value, &mut out)?;
                Ok(Reply { status, content_type: Some("application/json"), body: Bytes::from(out) })
            }
            V::Null => Ok(Reply { status, content_type: Some("text/html; charset=utf-8"), body: Bytes::new() }),
            V::Date(_) => crate::value::fallback("returning a date"),
            other => Ok(Reply { status, content_type: Some("text/html; charset=utf-8"), body: Bytes::from(to_str(other)?.to_vec()) }),
        }
    }

    pub fn json_value(value: &V, status: u16) -> Result<Self> {
        let mut out = Vec::with_capacity(256);
        json_encode(value, &mut out)?;
        Ok(Reply { status, content_type: Some("application/json"), body: Bytes::from(out) })
    }

    pub fn no_content(status: u16) -> Self {
        Reply { status, content_type: None, body: Bytes::new() }
    }
}
struct Server {
    state: State,
    router: Router,
    upstream: Option<(String, Client<HttpConnector, Body>)>,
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
        server.router.native_count(),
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

const MAX_BODY: u64 = 1 << 20;

async fn handle(server: &Server, request: Request<Incoming>, peer: SocketAddr) -> Response<Body> {
    let down = server.state.config.down_file.as_deref().is_some_and(|file| std::path::Path::new(file).exists());
    let path = request.uri().path();
    if down || path.contains('%') || path.contains("//") {
        return proxy(server, request.map(|b| b.boxed()), peer).await;
    }

    let Some((route, params)) = server.router.find(request.method(), path) else {
        return proxy(server, request.map(|b| b.boxed()), peer).await;
    };
    let (Some(handler), true) = (route.handler, overridable(&request)) else {
        return proxy(server, request.map(|b| b.boxed()), peer).await;
    };

    let has_body = !matches!(*request.method(), Method::GET | Method::HEAD);
    let length = request.headers().get(CONTENT_LENGTH).and_then(|v| v.to_str().ok()).and_then(|v| v.parse::<u64>().ok());
    if length.is_some_and(|l| l > MAX_BODY) || (has_body && length.is_none() && request.headers().contains_key(TRANSFER_ENCODING)) {
        return proxy(server, request.map(|b| b.boxed()), peer).await;
    }

    let (parts, body) = request.into_parts();
    let body = match body.collect().await {
        Ok(collected) => collected.to_bytes(),
        Err(_) => return plain(StatusCode::BAD_REQUEST, "Bad Request"),
    };

    let outcome = native(server, &parts, &body, route, handler, &params, peer);
    match outcome {
        Ok(Some((response, writes))) => match db::write(writes).await {
            Ok(()) => response,
            Err(error) => {
                eprintln!("arknox native server: {} {}: {error}", parts.method, parts.uri.path());
                plain(StatusCode::INTERNAL_SERVER_ERROR, "Server Error")
            }
        },
        Ok(None) => proxy(server, Request::from_parts(parts, full(body)), peer).await,
        Err((error, wrote)) => {
            if wrote {
                eprintln!("arknox native server: {} {} failed after writing: {error}", parts.method, parts.uri.path());
                return plain(StatusCode::INTERNAL_SERVER_ERROR, "Server Error");
            }
            if error.downcast_ref::<Fallback>().is_none() || std::env::var_os("ARKNOX_NATIVE_TRACE").is_some() {
                eprintln!("arknox native server: {} {}: {error}; served by PHP", parts.method, parts.uri.path());
            }
            proxy(server, Request::from_parts(parts, full(body)), peer).await
        }
    }
}

/// `Request::expectsJson()`, answered only when the Accept header is unambiguous; any other
/// request gets its validation errors from PHP.
fn expects_json(headers: &hyper::HeaderMap) -> bool {
    let accept = match headers.get_all(hyper::header::ACCEPT).iter().collect::<Vec<_>>().as_slice() {
        [] => None,
        [one] => match one.to_str() {
            Ok(v) => Some(v.trim().to_ascii_lowercase()),
            Err(_) => return false,
        },
        _ => return false,
    };
    let ajax = headers.get("x-requested-with").is_some_and(|v| v.as_bytes() == b"XMLHttpRequest") && !headers.contains_key("x-pjax");
    match accept.as_deref() {
        None | Some("") => ajax,
        Some(accept) if accept.contains(',') => false,
        Some(accept) => {
            let media = accept.split(';').next().unwrap_or("").trim();
            media.contains("/json") || media.contains("+json") || (ajax && (media == "*/*" || media == "*"))
        }
    }
}

/// Laravel honours `_method` and X-HTTP-Method-Override on POST; those requests go to PHP.
fn overridable<B>(request: &Request<B>) -> bool {
    if request.method() != Method::POST {
        return true;
    }
    !request.headers().contains_key("x-http-method-override") && !request.uri().query().is_some_and(|q| q.contains("_method"))
}

type Outcome = std::result::Result<Option<(Response<Body>, Vec<db::Write>)>, (crate::Error, bool)>;

fn native(server: &Server, parts: &hyper::http::request::Parts, body: &Bytes, route: &Route, handler: Handler, params: &[String], peer: SocketAddr) -> Outcome {
    let state = &server.state;
    let head = parts.method == Method::HEAD;
    let path = parts.uri.path();
    let query = parts.uri.query().filter(|q| !q.is_empty());
    let content_type = parts.headers.get(CONTENT_TYPE).and_then(|v| v.to_str().ok());
    if body.windows(9).any(|w| w == b"\"_method\"") {
        return Ok(None);
    }

    let expects_json = expects_json(&parts.headers);
    let mut ctx = Ctx { path, query, csrf_token: "", params, content_type, body, expects_json, debug: state.config.debug, wrote: false, query_cache: None, json_cache: None };

    if route.kind == Kind::Api {
        let reply = handler(&mut ctx).map_err(|e| (e, ctx.wrote))?;
        let cors = if route.cors { state.config.cors.as_slice() } else { &[] };
        return Ok(Some((build(reply, Vec::new(), cors, head), Vec::new())));
    }

    let cookie_header: String = parts.headers.get_all(COOKIE).iter().filter_map(|v| v.to_str().ok()).collect::<Vec<_>>().join("; ");
    let cookies = parse_cookies(&cookie_header);

    let session = match session::start(state, &cookies).map_err(|e| (e, false))? {
        Started::Ready(session) => session,
        Started::NeedsPhp => return Ok(None),
    };

    ctx.csrf_token = session.token();
    let reply = handler(&mut ctx).map_err(|e| (e, ctx.wrote))?;
    let wrote = ctx.wrote;
    drop(ctx);

    let host = parts.headers.get(HOST).and_then(|h| h.to_str().ok()).unwrap_or("localhost");
    let ip = peer.ip().to_string();
    let user_agent = parts.headers.get(USER_AGENT).and_then(|h| h.to_str().ok()).unwrap_or("");

    let info = RequestInfo {
        method_is_get: parts.method == Method::GET,
        full_url: full_url("http", host, path, query),
        route_name: route.name,
        ip: &ip,
        user_agent,
        secure: false,
    };
    let (set_cookies, writes) = session::finish(state, session, &info).map_err(|e| (e, wrote))?;

    Ok(Some((build(reply, set_cookies, &state.config.headers, head), writes)))
}

fn full(body: Bytes) -> Body {
    Full::new(body).map_err(|never| match never {}).boxed()
}

fn build(reply: Reply, cookies: Vec<String>, extra_headers: &[(String, String)], head: bool) -> Response<Body> {
    let mut response = Response::new(if head || reply.body.is_empty() { empty() } else { full(reply.body) });
    *response.status_mut() = StatusCode::from_u16(reply.status).unwrap_or(StatusCode::OK);
    let symfony_reason: Option<&'static [u8]> = match reply.status {
        203 => Some(b"Non-Authoritative Information"),
        413 => Some(b"Content Too Large"),
        422 => Some(b"Unprocessable Content"),
        _ => None,
    };
    if let Some(reason) = symfony_reason {
        response.extensions_mut().insert(hyper::ext::ReasonPhrase::from_static(reason));
    }

    let headers = response.headers_mut();
    if let Some(content_type) = reply.content_type {
        headers.insert(CONTENT_TYPE, HeaderValue::from_static(content_type));
    }
    headers.insert(CACHE_CONTROL, HeaderValue::from_static("no-cache, private"));
    for (name, value) in extra_headers {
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

async fn proxy(server: &Server, request: Request<Body>, peer: SocketAddr) -> Response<Body> {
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
