#[derive(Clone, Debug, PartialEq)]
pub enum Value {
    Null,
    Bool(bool),
    Int(i64),
    Float(f64),
    Str(Vec<u8>),
    Array(Vec<(Key, Value)>),
}

#[derive(Clone, Debug, PartialEq)]
pub enum Key {
    Int(i64),
    Str(Vec<u8>),
}

impl Key {
    pub fn str(text: &str) -> Self {
        Key::Str(text.as_bytes().to_vec())
    }
}

impl Value {
    pub fn str(text: &str) -> Self {
        Value::Str(text.as_bytes().to_vec())
    }

    pub fn empty_array() -> Self {
        Value::Array(Vec::new())
    }

    pub fn get(&self, key: &str) -> Option<&Value> {
        match self {
            Value::Array(items) => items.iter().find(|(k, _)| matches!(k, Key::Str(s) if s == key.as_bytes())).map(|(_, v)| v),
            _ => None,
        }
    }

    pub fn get_mut(&mut self, key: &str) -> Option<&mut Value> {
        match self {
            Value::Array(items) => items.iter_mut().find(|(k, _)| matches!(k, Key::Str(s) if s == key.as_bytes())).map(|(_, v)| v),
            _ => None,
        }
    }

    pub fn as_str(&self) -> Option<&str> {
        match self {
            Value::Str(bytes) => std::str::from_utf8(bytes).ok(),
            _ => None,
        }
    }

    pub fn set(&mut self, key: &str, value: Value) {
        if !matches!(self, Value::Array(_)) {
            *self = Value::empty_array();
        }
        if let Some(existing) = self.get_mut(key) {
            *existing = value;
        } else if let Value::Array(items) = self {
            items.push((Key::str(key), value));
        }
    }

    pub fn remove(&mut self, key: &[u8]) {
        if let Value::Array(items) = self {
            items.retain(|(k, _)| !matches!(k, Key::Str(s) if s == key));
        }
    }

    pub fn serialize(&self) -> Vec<u8> {
        let mut out = Vec::with_capacity(256);
        write_value(&mut out, self);
        out
    }

    pub fn unserialize(input: &[u8]) -> Option<Value> {
        let mut parser = Parser { input, pos: 0 };
        let value = parser.value()?;
        (parser.pos == input.len()).then_some(value)
    }
}

fn write_value(out: &mut Vec<u8>, value: &Value) {
    match value {
        Value::Null => out.extend_from_slice(b"N;"),
        Value::Bool(b) => out.extend_from_slice(if *b { b"b:1;" } else { b"b:0;" }),
        Value::Int(i) => out.extend_from_slice(format!("i:{i};").as_bytes()),
        Value::Float(f) => out.extend_from_slice(format!("d:{};", float_repr(*f, 'E')).as_bytes()),
        Value::Str(s) => write_string(out, s),
        Value::Array(items) => {
            out.extend_from_slice(format!("a:{}:{{", items.len()).as_bytes());
            for (key, item) in items {
                match key {
                    Key::Int(i) => out.extend_from_slice(format!("i:{i};").as_bytes()),
                    Key::Str(s) => write_string(out, s),
                }
                write_value(out, item);
            }
            out.push(b'}');
        }
    }
}

fn write_string(out: &mut Vec<u8>, s: &[u8]) {
    out.extend_from_slice(format!("s:{}:\"", s.len()).as_bytes());
    out.extend_from_slice(s);
    out.extend_from_slice(b"\";");
}

/// PHP's float output with serialize_precision -1 (json_encode, serialize, var_export):
/// the shortest round-trip digits, in exponent form below 1e-4 and from 1e17 up.
pub fn php_float(f: f64) -> String {
    float_repr(f, 'e')
}

pub fn float_repr(f: f64, e: char) -> String {
    if f.is_nan() {
        return "NAN".into();
    }
    if f.is_infinite() {
        return if f > 0.0 { "INF".into() } else { "-INF".into() };
    }
    if f == 0.0 {
        return if f.is_sign_negative() { "-0".into() } else { "0".into() };
    }
    let sci = format!("{:e}", f);
    let (mantissa, exponent) = sci.split_once('e').unwrap_or((&sci, "0"));
    let exponent: i32 = exponent.parse().unwrap_or(0);
    if (-4..17).contains(&exponent) {
        return format!("{}", f);
    }
    let mantissa = if mantissa.contains('.') { mantissa.to_string() } else { format!("{mantissa}.0") };
    format!("{mantissa}{e}{}{}", if exponent < 0 { '-' } else { '+' }, exponent.abs())
}

struct Parser<'a> {
    input: &'a [u8],
    pos: usize,
}

impl Parser<'_> {
    fn value(&mut self) -> Option<Value> {
        let tag = *self.input.get(self.pos)?;
        match tag {
            b'N' => {
                self.expect(b"N;")?;
                Some(Value::Null)
            }
            b'b' => {
                self.expect(b"b:")?;
                let n = self.until(b';')?;
                Some(Value::Bool(n == b"1"))
            }
            b'i' => {
                self.expect(b"i:")?;
                Some(Value::Int(std::str::from_utf8(self.until(b';')?).ok()?.parse().ok()?))
            }
            b'd' => {
                self.expect(b"d:")?;
                let raw = std::str::from_utf8(self.until(b';')?).ok()?;
                Some(Value::Float(match raw {
                    "INF" => f64::INFINITY,
                    "-INF" => f64::NEG_INFINITY,
                    "NAN" => f64::NAN,
                    _ => raw.parse().ok()?,
                }))
            }
            b's' => Some(Value::Str(self.string()?)),
            b'a' => {
                self.expect(b"a:")?;
                let count: usize = std::str::from_utf8(self.until(b':')?).ok()?.parse().ok()?;
                self.expect(b"{")?;
                let mut items = Vec::with_capacity(count);
                for _ in 0..count {
                    let key = match self.value()? {
                        Value::Int(i) => Key::Int(i),
                        Value::Str(s) => Key::Str(s),
                        _ => return None,
                    };
                    items.push((key, self.value()?));
                }
                self.expect(b"}")?;
                Some(Value::Array(items))
            }
            _ => None,
        }
    }

    fn string(&mut self) -> Option<Vec<u8>> {
        self.expect(b"s:")?;
        let len: usize = std::str::from_utf8(self.until(b':')?).ok()?.parse().ok()?;
        self.expect(b"\"")?;
        let bytes = self.input.get(self.pos..self.pos + len)?.to_vec();
        self.pos += len;
        self.expect(b"\";")?;
        Some(bytes)
    }

    fn expect(&mut self, token: &[u8]) -> Option<()> {
        self.input.get(self.pos..)?.starts_with(token).then(|| self.pos += token.len())
    }

    fn until(&mut self, end: u8) -> Option<&[u8]> {
        let start = self.pos;
        let offset = self.input.get(start..)?.iter().position(|b| *b == end)?;
        self.pos = start + offset + 1;
        Some(&self.input[start..start + offset])
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn round_trips_a_laravel_session() {
        let raw = br#"a:3:{s:6:"_token";s:40:"G2FTWN9KlVVr8p2eQHFXmzOGYW3aq9aMCUbsAdz7";s:9:"_previous";a:2:{s:3:"url";s:32:"http://127.0.0.1:9004/bench/json";s:5:"route";N;}s:6:"_flash";a:2:{s:3:"old";a:0:{}s:3:"new";a:0:{}}}"#;
        let value = Value::unserialize(raw).unwrap();
        assert_eq!(value.serialize(), raw.to_vec());
    }

    #[test]
    fn rejects_objects() {
        assert!(Value::unserialize(br#"a:1:{s:6:"errors";O:8:"stdClass":0:{}}"#).is_none());
    }
}
