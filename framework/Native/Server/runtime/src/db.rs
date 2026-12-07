use std::cell::RefCell;
use std::sync::{mpsc, OnceLock};
use std::time::Duration;

use rusqlite::types::ValueRef;
use rusqlite::{params_from_iter, Connection, OpenFlags, ToSql};
use tokio::sync::oneshot;

use crate::output::Json;
use crate::Result;

static DATABASE: OnceLock<Settings> = OnceLock::new();

struct Settings {
    path: String,
    synchronous: Option<String>,
    busy_timeout: u64,
}

thread_local! {
    static CONNECTION: RefCell<Option<Connection>> = const { RefCell::new(None) };
}

pub fn configure(path: String, synchronous: Option<String>, busy_timeout: u64) {
    let _ = DATABASE.set(Settings { path, synchronous, busy_timeout });
}

pub fn with<T>(f: impl FnOnce(&Connection) -> Result<T>) -> Result<T> {
    CONNECTION.with(|cell| {
        let mut slot = cell.borrow_mut();
        if slot.is_none() {
            *slot = Some(open()?);
        }
        f(slot.as_ref().expect("connection was just opened"))
    })
}

fn open() -> Result<Connection> {
    let settings = DATABASE.get().ok_or("no SQLite database is configured for the native server")?;
    let connection = Connection::open_with_flags(&settings.path, OpenFlags::SQLITE_OPEN_READ_WRITE | OpenFlags::SQLITE_OPEN_NO_MUTEX)?;
    connection.busy_timeout(Duration::from_millis(settings.busy_timeout))?;
    if let Some(synchronous) = &settings.synchronous {
        connection.execute_batch(&format!("PRAGMA synchronous = {synchronous}"))?;
    }
    connection.set_prepared_statement_cache_capacity(64);
    Ok(connection)
}

pub struct Write {
    pub sql: String,
    pub params: Vec<Param>,
}

type Job = (Vec<Write>, oneshot::Sender<std::result::Result<(), String>>);

static WRITER: OnceLock<mpsc::Sender<Job>> = OnceLock::new();

/// Writes go through one thread that commits everything waiting in a single transaction
/// (group commit): SQLite allows one writer, so concurrent requests share one commit instead
/// of queueing on the database lock. The caller still waits until its rows are committed.
pub async fn write(batch: Vec<Write>) -> Result<()> {
    if batch.is_empty() {
        return Ok(());
    }
    let (reply, done) = oneshot::channel();
    WRITER.get_or_init(spawn_writer).send((batch, reply)).map_err(|_| "the database writer stopped")?;
    done.await.map_err(|_| "the database writer stopped")?.map_err(Into::into)
}

fn spawn_writer() -> mpsc::Sender<Job> {
    let (sender, receiver) = mpsc::channel::<Job>();
    std::thread::spawn(move || {
        let connection = open();
        while let Ok(first) = receiver.recv() {
            let mut jobs = vec![first];
            while jobs.len() < 1024 {
                match receiver.try_recv() {
                    Ok(job) => jobs.push(job),
                    Err(_) => break,
                }
            }
            let results = match &connection {
                Ok(connection) => commit(connection, &jobs),
                Err(error) => jobs.iter().map(|_| Err(error.to_string())).collect(),
            };
            for ((_, reply), result) in jobs.into_iter().zip(results) {
                let _ = reply.send(result);
            }
        }
    });
    sender
}

fn commit(connection: &Connection, jobs: &[Job]) -> Vec<std::result::Result<(), String>> {
    if let Err(error) = connection.execute_batch("BEGIN IMMEDIATE") {
        return jobs.iter().map(|_| Err(error.to_string())).collect();
    }
    let results: Vec<_> = jobs
        .iter()
        .map(|(batch, _)| {
            batch.iter().try_for_each(|write| {
                connection.prepare_cached(&write.sql).and_then(|mut statement| statement.execute(params_from_iter(&write.params))).map(|_| ()).map_err(|e| e.to_string())
            })
        })
        .collect();
    if let Err(error) = connection.execute_batch("COMMIT") {
        let _ = connection.execute_batch("ROLLBACK");
        return jobs.iter().map(|_| Err(error.to_string())).collect();
    }
    results
}

#[derive(Clone, Debug)]
pub enum Param {
    Null,
    Int(i64),
    Float(f64),
    Text(String),
}

impl ToSql for Param {
    fn to_sql(&self) -> rusqlite::Result<rusqlite::types::ToSqlOutput<'_>> {
        Ok(match self {
            Param::Null => rusqlite::types::ToSqlOutput::from(rusqlite::types::Null),
            Param::Int(i) => (*i).into(),
            Param::Float(f) => (*f).into(),
            Param::Text(s) => s.as_str().into(),
        })
    }
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub enum Cast {
    Plain,
    Hidden,
    DateTime,
    Bool,
    Int,
    Float,
    Json,
}

pub fn scalar_int(sql: &str, params: &[Param]) -> Result<i64> {
    with(|db| {
        let mut statement = db.prepare_cached(sql)?;
        let value = statement.query_row(params_from_iter(params), |row| match row.get_ref(0)? {
            ValueRef::Integer(i) => Ok(i),
            ValueRef::Real(f) => Ok(f as i64),
            ValueRef::Text(t) => Ok(std::str::from_utf8(t).ok().and_then(|s| s.parse().ok()).unwrap_or(0)),
            _ => Ok(0),
        })?;
        Ok(value)
    })
}

pub fn rows_json(out: &mut Json, sql: &str, params: &[Param], casts: &[(&str, Cast)], single: bool) -> Result<()> {
    with(|db| {
        let mut statement = db.prepare_cached(sql)?;
        let columns: Vec<(String, Cast)> = statement
            .column_names()
            .iter()
            .map(|name| (name.to_string(), casts.iter().find(|(c, _)| c == name).map_or(Cast::Plain, |(_, cast)| *cast)))
            .collect();

        let mut rows = statement.query(params_from_iter(params))?;
        let mut first = true;

        if !single {
            out.raw("[");
        }
        while let Some(row) = rows.next()? {
            if !first {
                out.raw(",");
            }
            first = false;
            out.raw("{");
            let mut first_column = true;
            for (index, (name, cast)) in columns.iter().enumerate() {
                if *cast == Cast::Hidden {
                    continue;
                }
                if !first_column {
                    out.raw(",");
                }
                first_column = false;
                out.string(name);
                out.raw(":");
                write_column(out, row.get_ref(index)?, *cast);
            }
            out.raw("}");
            if single {
                break;
            }
        }
        if single && first {
            out.null();
        }
        if !single {
            out.raw("]");
        }
        Ok(())
    })
}

pub fn query_one<T>(sql: &str, params: &[Param], map: impl FnOnce(&rusqlite::Row<'_>) -> rusqlite::Result<T>) -> Result<Option<T>> {
    with(|db| {
        let mut statement = db.prepare_cached(sql)?;
        let mut rows = statement.query(params_from_iter(params))?;
        match rows.next()? {
            Some(row) => Ok(Some(map(row)?)),
            None => Ok(None),
        }
    })
}

fn write_column(out: &mut Json, value: ValueRef<'_>, cast: Cast) {
    match (value, cast) {
        (ValueRef::Null, _) => out.null(),
        (ValueRef::Integer(i), Cast::Bool) => out.bool(i != 0),
        (ValueRef::Integer(i), Cast::Float) => out.float(i as f64),
        (ValueRef::Integer(i), _) => out.int(i),
        (ValueRef::Real(f), Cast::Int) => out.int(f as i64),
        (ValueRef::Real(f), _) => out.float(f),
        (ValueRef::Text(t), cast) => {
            let text = String::from_utf8_lossy(t);
            match cast {
                Cast::DateTime => out.string(&iso_datetime(&text)),
                Cast::Json => out.raw(&text),
                Cast::Int => out.int(text.parse().unwrap_or(0)),
                Cast::Bool => out.bool(!(text.is_empty() || text == "0")),
                _ => out.string(&text),
            }
        }
        (ValueRef::Blob(b), _) => out.string(&String::from_utf8_lossy(b)),
    }
}

fn iso_datetime(text: &str) -> String {
    let bytes = text.as_bytes();
    if bytes.len() >= 19 && bytes[10] == b' ' {
        let fraction = text.get(20..).filter(|f| !f.is_empty()).unwrap_or("");
        let micros = format!("{:0<6}", fraction.chars().take(6).collect::<String>());
        return format!("{}T{}.{}Z", &text[..10], &text[11..19], micros);
    }
    text.to_string()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn formats_timestamps_like_carbon() {
        assert_eq!(iso_datetime("2026-12-06 22:10:54"), "2026-12-06T22:10:54.000000Z");
    }
}
