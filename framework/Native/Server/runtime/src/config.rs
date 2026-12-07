use base64::engine::general_purpose::STANDARD as B64;
use base64::Engine;
use serde_json::Value;

use crate::Result;

pub struct Config {
    pub host: String,
    pub port: u16,
    pub upstream: Option<String>,
    pub key: Vec<u8>,
    pub previous_keys: Vec<Vec<u8>>,
    pub database: Option<String>,
    pub synchronous: Option<String>,
    pub busy_timeout: u64,
    pub headers: Vec<(String, String)>,
    pub cors: Vec<(String, String)>,
    pub debug: bool,
    pub hsts: Option<String>,
    pub down_file: Option<String>,
    pub session: SessionConfig,
}

pub struct SessionConfig {
    pub driver: String,
    pub cookie: String,
    pub lifetime: i64,
    pub expire_on_close: bool,
    pub path: String,
    pub domain: Option<String>,
    pub secure: Option<bool>,
    pub http_only: bool,
    pub same_site: Option<String>,
    pub partitioned: bool,
    pub lottery: (u32, u32),
    pub table: String,
}

impl Config {
    pub fn from_json(text: &str) -> Result<Self> {
        let root: Value = serde_json::from_str(text)?;
        let session = &root["session"];

        Ok(Config {
            host: string(&root["host"]).unwrap_or_else(|| "127.0.0.1".into()),
            port: root["port"].as_u64().unwrap_or(8000) as u16,
            upstream: string(&root["upstream"]),
            key: decode_key(root["key"].as_str().ok_or("config is missing the application key")?)?,
            previous_keys: root["previous_keys"]
                .as_array()
                .map(|keys| keys.iter().filter_map(Value::as_str).filter_map(|k| decode_key(k).ok()).collect())
                .unwrap_or_default(),
            database: string(&root["database"]),
            synchronous: string(&root["synchronous"]).filter(|s| ["off", "normal", "full", "extra"].contains(&s.to_lowercase().as_str())),
            busy_timeout: root["busy_timeout"].as_u64().unwrap_or(5000),
            headers: pairs(&root["headers"]),
            cors: pairs(&root["cors"]),
            debug: root["debug"].as_bool().unwrap_or(true),
            hsts: string(&root["hsts"]),
            down_file: string(&root["down_file"]),
            session: SessionConfig {
                driver: string(&session["driver"]).unwrap_or_else(|| "database".into()),
                cookie: string(&session["cookie"]).unwrap_or_else(|| "arknox-session".into()),
                lifetime: session["lifetime"].as_i64().unwrap_or(120),
                expire_on_close: session["expire_on_close"].as_bool().unwrap_or(false),
                path: string(&session["path"]).unwrap_or_else(|| "/".into()),
                domain: string(&session["domain"]),
                secure: session["secure"].as_bool(),
                http_only: session["http_only"].as_bool().unwrap_or(true),
                same_site: string(&session["same_site"]),
                partitioned: session["partitioned"].as_bool().unwrap_or(false),
                lottery: (
                    session["lottery"][0].as_u64().unwrap_or(2) as u32,
                    session["lottery"][1].as_u64().unwrap_or(100) as u32,
                ),
                table: string(&session["table"]).unwrap_or_else(|| "sessions".into()),
            },
        })
    }
}

fn string(value: &Value) -> Option<String> {
    value.as_str().filter(|s| !s.is_empty()).map(str::to_string)
}

fn decode_key(key: &str) -> Result<Vec<u8>> {
    let bytes = match key.strip_prefix("base64:") {
        Some(encoded) => B64.decode(encoded)?,
        None => key.as_bytes().to_vec(),
    };
    if bytes.len() != 32 {
        return Err("the native server supports AES-256-CBC keys only".into());
    }
    Ok(bytes)
}

fn pairs(value: &serde_json::Value) -> Vec<(String, String)> {
    value
        .as_array()
        .map(|pairs| pairs.iter().filter_map(|pair| Some((pair[0].as_str()?.to_string(), pair[1].as_str()?.to_string()))).collect())
        .unwrap_or_default()
}
