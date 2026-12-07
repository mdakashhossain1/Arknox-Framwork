use base64::engine::general_purpose::STANDARD as B64;
use base64::Engine;
use rand::Rng;

use crate::config::SessionConfig;
use crate::crypt::random_alnum;
use crate::db::{self, Param, Write};
use crate::output::Json;
use crate::php::Value;
use crate::{now, Result, State};

pub struct Session {
    pub id: String,
    pub data: Value,
    exists: bool,
    stored: Option<(String, i64)>,
}

pub enum Started {
    Ready(Session),
    NeedsPhp,
}

impl Session {
    pub fn token(&self) -> &str {
        self.data.get("_token").and_then(Value::as_str).unwrap_or("")
    }
}

pub fn start(state: &State, cookies: &[(&str, &str)]) -> Result<Started> {
    let config = &state.config.session;

    let id = cookie(cookies, &config.cookie)
        .and_then(|raw| state.encrypter.decrypt_cookie(&config.cookie, raw))
        .filter(|id| id.len() == 40 && id.bytes().all(|b| b.is_ascii_alphanumeric()));

    let mut session = match id {
        Some(id) => match load(state, cookies, id)? {
            Some(session) => session,
            None => return Ok(Started::NeedsPhp),
        },
        None => Session { id: random_alnum(40), data: Value::empty_array(), exists: false, stored: None },
    };

    if session.data.get("_token").is_none() {
        session.data.set("_token", Value::str(&random_alnum(40)));
    }

    if let Value::Array(items) = &session.data {
        if items.iter().any(|(key, _)| matches!(key, crate::php::Key::Str(k) if k.starts_with(b"login_"))) {
            return Ok(Started::NeedsPhp);
        }
    }

    Ok(Started::Ready(session))
}

fn load(state: &State, cookies: &[(&str, &str)], id: String) -> Result<Option<Session>> {
    let config = &state.config.session;

    match config.driver.as_str() {
        "database" => {
            let sql = format!("select \"payload\", \"last_activity\" from \"{}\" where \"id\" = ? limit 1", config.table);
            let row = db::query_one(&sql, &[Param::Text(id.clone())], |row| Ok((row.get::<_, String>(0)?, row.get::<_, i64>(1)?)))?;

            let Some((payload, last_activity)) = row else {
                return Ok(Some(Session { id, data: Value::empty_array(), exists: false, stored: None }));
            };

            let expired = last_activity < now() - config.lifetime * 60;
            let data = if expired { Some(Value::empty_array()) } else { decode(&B64.decode(&payload).unwrap_or_default()) };

            Ok(data.map(|data| Session { id, data, exists: true, stored: Some((payload, last_activity)) }))
        }
        "cookie" => {
            let data = cookie(cookies, &id)
                .and_then(|raw| state.encrypter.decrypt_cookie(&id, raw))
                .and_then(|json| serde_json::from_str::<serde_json::Value>(&json).ok())
                .filter(|json| json["expires"].as_i64().is_some_and(|expires| now() <= expires))
                .and_then(|json| json["data"].as_str().map(str::to_string));

            Ok(match data {
                Some(serialized) => decode(serialized.as_bytes()).map(|data| Session { id, data, exists: true, stored: None }),
                None => Some(Session { id, data: Value::empty_array(), exists: false, stored: None }),
            })
        }
        _ => Ok(Some(Session { id, data: Value::empty_array(), exists: false, stored: None })),
    }
}

/// `None` means PHP stored something the native runtime cannot represent, such as an object.
fn decode(serialized: &[u8]) -> Option<Value> {
    match Value::unserialize(serialized) {
        Some(value @ Value::Array(_)) => Some(value),
        _ if serialized.windows(2).any(|w| w == b"O:" || w == b"C:") => None,
        _ => Some(Value::empty_array()),
    }
}

pub struct RequestInfo<'a> {
    pub method_is_get: bool,
    pub full_url: String,
    pub route_name: Option<&'static str>,
    pub ip: &'a str,
    pub user_agent: &'a str,
    pub secure: bool,
}

pub fn finish(state: &State, mut session: Session, request: &RequestInfo<'_>) -> Result<(Vec<String>, Vec<Write>)> {
    let config = &state.config.session;

    if request.method_is_get {
        let mut previous = session.data.get("_previous").cloned().unwrap_or_else(Value::empty_array);
        previous.set("url", Value::str(&request.full_url));
        previous.set("route", request.route_name.map_or(Value::Null, Value::str));
        session.data.set("_previous", previous);
    }

    let expires = if config.expire_on_close { 0 } else { now() + config.lifetime * 60 };
    let secure = config.secure.unwrap_or(request.secure);

    let mut cookies = vec![
        cookie_header(config, "XSRF-TOKEN", &state.encrypter.encrypt_cookie("XSRF-TOKEN", session.token()), expires, secure, false),
        cookie_header(config, &config.cookie, &state.encrypter.encrypt_cookie(&config.cookie, &session.id), expires, secure, config.http_only),
    ];

    age_flash_data(&mut session.data);
    let serialized = session.data.serialize();

    let mut writes = Vec::new();
    match config.driver.as_str() {
        "database" => {
            writes.extend(save_to_database(config, &session, &serialized, request));
            writes.extend(collect_garbage(config));
        }
        "cookie" => {
            let mut json = Json::new();
            json.raw("{\"data\":");
            json.string(&String::from_utf8_lossy(&serialized));
            json.raw(",\"expires\":");
            json.int(now() + config.lifetime * 60);
            json.raw("}");
            let value = String::from_utf8(json.into_bytes())?;
            cookies.push(cookie_header(config, &session.id, &state.encrypter.encrypt_cookie(&session.id, &value), expires, secure, true));
        }
        _ => {}
    }

    Ok((cookies, writes))
}

fn age_flash_data(data: &mut Value) {
    let old: Vec<Vec<u8>> = match data.get("_flash").and_then(|flash| flash.get("old")) {
        Some(Value::Array(items)) => items.iter().filter_map(|(_, v)| if let Value::Str(s) = v { Some(s.clone()) } else { None }).collect(),
        _ => Vec::new(),
    };
    for key in old {
        data.remove(&key);
    }

    let new = data.get("_flash").and_then(|flash| flash.get("new")).cloned().unwrap_or_else(Value::empty_array);
    let mut flash = data.get("_flash").cloned().unwrap_or_else(Value::empty_array);
    flash.set("old", new);
    flash.set("new", Value::empty_array());
    data.set("_flash", flash);
}

fn save_to_database(config: &SessionConfig, session: &Session, serialized: &[u8], request: &RequestInfo<'_>) -> Option<Write> {
    let payload = B64.encode(serialized);
    let time = now();

    if let Some((stored_payload, stored_at)) = &session.stored {
        if *stored_payload == payload && time - stored_at < 60 {
            return None;
        }
    }

    let user_agent: String = request.user_agent.chars().take(500).collect();
    let params = vec![
        Param::Text(payload),
        Param::Int(time),
        Param::Null,
        Param::Text(request.ip.to_string()),
        Param::Text(user_agent),
        Param::Text(session.id.clone()),
    ];

    let sql = if session.exists {
        format!(
            "update \"{}\" set \"payload\" = ?, \"last_activity\" = ?, \"user_id\" = ?, \"ip_address\" = ?, \"user_agent\" = ? where \"id\" = ?",
            config.table
        )
    } else {
        format!(
            "insert into \"{}\" (\"payload\", \"last_activity\", \"user_id\", \"ip_address\", \"user_agent\", \"id\") values (?, ?, ?, ?, ?, ?)",
            config.table
        )
    };
    Some(Write { sql, params })
}

fn collect_garbage(config: &SessionConfig) -> Option<Write> {
    let (chance, out_of) = config.lottery;
    (rand::thread_rng().gen_range(1..=out_of.max(1)) <= chance).then(|| Write {
        sql: format!("delete from \"{}\" where \"last_activity\" <= ?", config.table),
        params: vec![Param::Int(now() - config.lifetime * 60)],
    })
}

pub fn cookie<'a>(cookies: &[(&str, &'a str)], name: &str) -> Option<&'a str> {
    cookies.iter().find(|(n, _)| *n == name).map(|(_, v)| *v)
}

fn cookie_header(config: &SessionConfig, name: &str, value: &str, expires: i64, secure: bool, http_only: bool) -> String {
    use percent_encoding::{utf8_percent_encode, AsciiSet, NON_ALPHANUMERIC};
    const RAWURL: &AsciiSet = &NON_ALPHANUMERIC.remove(b'-').remove(b'_').remove(b'.').remove(b'~');

    let mut header = format!("{}={}", name, utf8_percent_encode(value, RAWURL));
    if expires != 0 {
        let date = httpdate::fmt_http_date(std::time::UNIX_EPOCH + std::time::Duration::from_secs(expires as u64));
        header.push_str(&format!("; expires={}; Max-Age={}", date, (expires - now()).max(0)));
    }
    if !config.path.is_empty() {
        header.push_str(&format!("; path={}", config.path));
    }
    if let Some(domain) = &config.domain {
        header.push_str(&format!("; domain={}", domain));
    }
    if secure {
        header.push_str("; secure");
    }
    if http_only {
        header.push_str("; httponly");
    }
    if let Some(same_site) = &config.same_site {
        header.push_str(&format!("; samesite={}", same_site.to_lowercase()));
    }
    if config.partitioned {
        header.push_str("; partitioned");
    }
    header
}
