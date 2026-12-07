pub mod config;
pub mod crypt;
pub mod db;
pub mod func;
pub mod output;
pub mod php;
pub mod request;
pub mod session;
pub mod value;
mod server;

use std::time::{SystemTime, UNIX_EPOCH};

pub use server::{run, Constraint, Ctx, Kind, Reply, Router};

use config::Config;
use crypt::Encrypter;

pub type Error = Box<dyn std::error::Error + Send + Sync>;
pub type Result<T> = std::result::Result<T, Error>;

pub struct State {
    pub config: Config,
    pub encrypter: Encrypter,
}

pub fn now() -> i64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map_or(0, |d| d.as_secs() as i64)
}

pub mod prelude {
    pub use crate::db::{self, Cast, Param};
    pub use crate::output::{Html, Json};
    pub use crate::request::{route_int, route_str, validate, Rule};
    pub use crate::value::{fallback, Arr, Class, Key, Model, V};
    pub use crate::{func, value as php};
    pub use regex;
    pub use crate::{Constraint, Ctx, Kind, Reply, Result, Router};
}
