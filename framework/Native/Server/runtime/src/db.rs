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

type Outcome = std::result::Result<Vec<(i64, i64)>, String>;
type Job = (Vec<Write>, oneshot::Sender<Outcome>);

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
    done.await.map_err(|_| "the database writer stopped")?.map(|_| ()).map_err(Into::into)
}

/// Runs writes from inside a compiled handler and returns, per statement, the number of
/// changed rows and the last insert id. The handler's thread waits for the group commit.
pub fn write_now(batch: Vec<Write>) -> Result<Vec<(i64, i64)>> {
    let (reply, done) = oneshot::channel();
    WRITER.get_or_init(spawn_writer).send((batch, reply)).map_err(|_| "the database writer stopped")?;
    tokio::task::block_in_place(|| done.blocking_recv()).map_err(|_| "the database writer stopped")?.map_err(Into::into)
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

fn commit(connection: &Connection, jobs: &[Job]) -> Vec<Outcome> {
    if let Err(error) = connection.execute_batch("BEGIN IMMEDIATE") {
        return jobs.iter().map(|_| Err(error.to_string())).collect();
    }
    let results: Vec<_> = jobs.iter().map(|(batch, _)| run_job(connection, batch)).collect();
    if let Err(error) = connection.execute_batch("COMMIT") {
        let _ = connection.execute_batch("ROLLBACK");
        return jobs.iter().map(|_| Err(error.to_string())).collect();
    }
    results
}

fn run_job(connection: &Connection, batch: &[Write]) -> Outcome {
    let savepoint = batch.len() > 1;
    if savepoint {
        connection.execute_batch("SAVEPOINT arknox_job").map_err(|e| e.to_string())?;
    }
    let mut outcome = Vec::with_capacity(batch.len());
    for write in batch {
        let result = connection
            .prepare_cached(&write.sql)
            .and_then(|mut statement| statement.execute(params_from_iter(&write.params)))
            .map(|changes| (changes as i64, connection.last_insert_rowid()));
        match result {
            Ok(pair) => outcome.push(pair),
            Err(error) => {
                if savepoint {
                    let _ = connection.execute_batch("ROLLBACK TO arknox_job; RELEASE arknox_job");
                }
                return Err(error.to_string());
            }
        }
    }
    if savepoint {
        connection.execute_batch("RELEASE arknox_job").map_err(|e| e.to_string())?;
    }
    Ok(outcome)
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

/// A value bound in a where clause. Laravel turns a null comparison into `is null`, which
/// changes the SQL, so null is left to PHP.
pub fn where_param(value: &crate::value::V) -> Result<Param> {
    if value.is_null() {
        return crate::value::fallback("a null value in a where clause");
    }
    param(value)
}

pub fn param(value: &crate::value::V) -> Result<Param> {
    use crate::value::{fallback, V};
    Ok(match value {
        V::Null => Param::Null,
        V::Int(i) => Param::Int(*i),
        V::Bool(b) => Param::Int(*b as i64),
        V::Str(s) => match std::str::from_utf8(s) {
            Ok(text) => Param::Text(text.to_string()),
            Err(_) => return fallback("binding a string that is not UTF-8"),
        },
        V::Date(micros) => Param::Text(crate::value::date_sql(*micros)),
        _ => return fallback("binding a value of this type"),
    })
}

fn column(value: ValueRef<'_>) -> Result<crate::value::V> {
    use crate::value::V;
    Ok(match value {
        ValueRef::Null => V::Null,
        ValueRef::Integer(i) => V::Int(i),
        ValueRef::Real(f) => V::Float(f),
        ValueRef::Text(t) | ValueRef::Blob(t) => V::bytes(t),
    })
}

/// `DB::table(...)->get()`: a Collection of stdClass rows, typed like pdo_sqlite returns them.
pub fn select(sql: &str, params: &[Param], first: bool) -> Result<crate::value::V> {
    use crate::value::{Arr, Class, Key, V};
    with(|db| {
        let mut statement = db.prepare_cached(sql)?;
        let names: Vec<Key> = statement.column_names().iter().map(|n| Key::str(n)).collect();
        let mut rows = statement.query(params_from_iter(params))?;
        let mut items = Vec::new();
        while let Some(row) = rows.next()? {
            let mut props = Arr::with_capacity(names.len());
            for (i, name) in names.iter().enumerate() {
                props.insert(name.clone(), column(row.get_ref(i)?)?);
            }
            items.push(V::object(Class::Std, props));
            if first {
                break;
            }
        }
        Ok(if first { items.pop().unwrap_or(V::Null) } else { V::object(Class::Collection, Arr::from_list(items)) })
    })
}

/// The first column of the first row, or null: aggregates such as `count()`.
pub fn scalar(sql: &str, params: &[Param]) -> Result<crate::value::V> {
    with(|db| {
        let mut statement = db.prepare_cached(sql)?;
        let mut rows = statement.query(params_from_iter(params))?;
        match rows.next()? {
            Some(row) => column(row.get_ref(0)?),
            None => Ok(crate::value::V::Null),
        }
    })
}
/// Eloquent `get()` / `first()`: models with their attribute casts applied the way
/// `getAttribute()` returns them (dates as Carbon, booleans as bool).
pub fn models(sql: &str, params: &[Param], first: bool, model: &'static crate::value::Model, casts: &[(&str, Cast)]) -> Result<crate::value::V> {
    use crate::value::{fallback, parse_date_sql, to_float, to_int, Arr, Class, Key, V};
    with(|db| {
        let mut statement = db.prepare_cached(sql)?;
        let names: Vec<String> = statement.column_names().iter().map(|n| n.to_string()).collect();
        let column_casts: Vec<Cast> = names.iter().map(|n| casts.iter().find(|(c, _)| c == n).map_or(Cast::Plain, |(_, cast)| *cast)).collect();
        let keys: Vec<Key> = names.iter().map(|n| Key::str(n)).collect();
        let mut rows = statement.query(params_from_iter(params))?;
        let mut items = Vec::new();
        while let Some(row) = rows.next()? {
            let mut attributes = Arr::with_capacity(keys.len());
            for (i, key) in keys.iter().enumerate() {
                let raw = column(row.get_ref(i)?)?;
                let value = match (column_casts[i], &raw) {
                    (_, V::Null) | (Cast::Plain | Cast::Hidden, _) => raw,
                    (Cast::DateTime, V::Str(s)) => match parse_date_sql(s) {
                        Some(micros) => V::Date(micros),
                        None => return fallback("a date column that is not Y-m-d H:i:s"),
                    },
                    (Cast::Bool, _) => V::Bool(raw.truthy()),
                    (Cast::Int, _) => V::Int(to_int(&raw)?),
                    (Cast::Float, _) => V::Float(to_float(&raw)?),
                    _ => return fallback("a cast the native server does not apply"),
                };
                attributes.insert(key.clone(), value);
            }
            items.push(V::model(model, attributes));
            if first {
                break;
            }
        }
        Ok(if first { items.pop().unwrap_or(V::Null) } else { V::object(Class::Collection, Arr::from_list(items)) })
    })
}

/// `$model->update($attributes)` for uncast columns: the UPDATE Eloquent would run for the
/// attributes that are dirty (`originalIsEquivalent`), or None when nothing changed.
pub fn update_plan(
    model: &crate::value::V,
    changes: &[(&str, &str, crate::value::V)],
    updated_at: Option<(&str, &str)>,
    table: &str,
    key: (&str, &str),
    now: i64,
) -> Result<Option<(Write, Vec<(crate::value::Key, crate::value::V)>)>> {
    use crate::value::{fallback, strict_eq, to_str, Class, Key, V};
    let V::Obj(object) = model else {
        return fallback("update() on a value that is not a model");
    };
    if !matches!(object.class, Class::Model(_)) {
        return fallback("update() on a value that is not a model");
    }
    let props = object.props.borrow();
    let original = object.original.borrow();
    let numeric = |v: &V| crate::func::is_numeric(v).truthy();
    let mut new_values: Vec<(Key, V)> = Vec::new();
    for (name, _, value) in changes {
        new_values.push((Key::str(name), value.clone()));
    }
    let mut merged = props.clone();
    for (k, v) in &new_values {
        merged.insert(k.clone(), v.clone());
    }
    let mut dirty: Vec<Key> = Vec::new();
    for (k, value) in merged.iter() {
        let same = match original.get(&k) {
            None => false,
            Some(V::Date(old)) => matches!(value, V::Date(new) if new == old),
            Some(_) if matches!(value, V::Date(_)) => false,
            Some(old) if strict_eq(value, old)? => true,
            Some(_) if value.is_null() => false,
            Some(old) => numeric(value) && numeric(old) && to_str(value)? == to_str(old)?,
        };
        if !same {
            dirty.push(k);
        }
    }
    if dirty.is_empty() {
        return Ok(None);
    }
    if let Some((name, _)) = updated_at {
        let k = Key::str(name);
        if !dirty.contains(&k) {
            merged.insert(k.clone(), V::Date(now));
            new_values.push((k.clone(), V::Date(now)));
            if !dirty.contains(&k) {
                dirty.push(k);
            }
        }
    }
    let ordered: Vec<Key> = merged.iter().map(|(k, _)| k).filter(|k| dirty.contains(k)).collect();
    let wrapped = |k: &Key| -> Option<&str> {
        changes.iter().find(|(n, _, _)| Key::str(n) == *k).map(|(_, w, _)| *w).or_else(|| updated_at.filter(|(n, _)| Key::str(n) == *k).map(|(_, w)| w))
    };
    let mut sql = format!("update {table} set ");
    let mut params = Vec::with_capacity(ordered.len() + 1);
    for (i, k) in ordered.iter().enumerate() {
        let Some(column) = wrapped(k) else {
            return fallback("a dirty attribute that update() did not set");
        };
        if i > 0 {
            sql.push_str(", ");
        }
        sql.push_str(column);
        sql.push_str(" = ?");
        params.push(param(merged.get(k).unwrap_or(&V::Null))?);
    }
    sql.push_str(" where ");
    sql.push_str(key.1);
    sql.push_str(" = ?");
    params.push(where_param(original.get(&Key::str(key.0)).unwrap_or(&V::Null))?);
    Ok(Some((Write { sql, params }, new_values)))
}

/// After a successful save: the new attribute values, and `syncOriginal()`.
pub fn saved(model: &crate::value::V, values: Vec<(crate::value::Key, crate::value::V)>) {
    if let crate::value::V::Obj(object) = model {
        let mut props = object.props.borrow_mut();
        for (k, v) in values {
            props.insert(k, v);
        }
        *object.original.borrow_mut() = props.clone();
    }
}
