use crate::php::php_float;

#[derive(Default)]
pub struct Json {
    buf: Vec<u8>,
}

impl Json {
    pub fn new() -> Self {
        Self { buf: Vec::with_capacity(512) }
    }

    pub fn raw(&mut self, text: &str) {
        self.buf.extend_from_slice(text.as_bytes());
    }

    pub fn int(&mut self, value: i64) {
        self.buf.extend_from_slice(value.to_string().as_bytes());
    }

    pub fn float(&mut self, value: f64) {
        self.buf.extend_from_slice(php_float(value).as_bytes());
    }

    pub fn bool(&mut self, value: bool) {
        self.raw(if value { "true" } else { "false" });
    }

    pub fn null(&mut self) {
        self.raw("null");
    }

    pub fn string(&mut self, value: &str) {
        self.buf.push(b'"');
        for ch in value.chars() {
            match ch {
                '"' => self.buf.extend_from_slice(b"\\\""),
                '\\' => self.buf.extend_from_slice(b"\\\\"),
                '/' => self.buf.extend_from_slice(b"\\/"),
                '\n' => self.buf.extend_from_slice(b"\\n"),
                '\r' => self.buf.extend_from_slice(b"\\r"),
                '\t' => self.buf.extend_from_slice(b"\\t"),
                '\u{8}' => self.buf.extend_from_slice(b"\\b"),
                '\u{c}' => self.buf.extend_from_slice(b"\\f"),
                c if (c as u32) < 0x20 || (c as u32) > 0x7e => {
                    let mut units = [0u16; 2];
                    for unit in c.encode_utf16(&mut units) {
                        self.buf.extend_from_slice(format!("\\u{:04x}", unit).as_bytes());
                    }
                }
                c => self.buf.push(c as u8),
            }
        }
        self.buf.push(b'"');
    }

    pub fn into_bytes(self) -> Vec<u8> {
        self.buf
    }
}

#[derive(Default)]
pub struct Html {
    buf: String,
}

impl Html {
    pub fn new() -> Self {
        Self { buf: String::with_capacity(4096) }
    }

    pub fn raw(&mut self, text: &str) {
        self.buf.push_str(text);
    }

    pub fn escaped(&mut self, text: &str) {
        for ch in text.chars() {
            match ch {
                '&' => self.buf.push_str("&amp;"),
                '<' => self.buf.push_str("&lt;"),
                '>' => self.buf.push_str("&gt;"),
                '"' => self.buf.push_str("&quot;"),
                '\'' => self.buf.push_str("&#039;"),
                c => self.buf.push(c),
            }
        }
    }

    pub fn escaped_int(&mut self, value: i64) {
        self.buf.push_str(&value.to_string());
    }

    pub fn into_bytes(self) -> Vec<u8> {
        self.buf.into_bytes()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn matches_php_json_encode() {
        let mut json = Json::new();
        json.string("a/b \u{e9} \"q\" \u{1F600}");
        let bs = char::from(92u8);
        let expected = format!("\"a{bs}/b {bs}u00e9 {bs}\"q{bs}\" {bs}ud83d{bs}ude00\"");
        assert_eq!(String::from_utf8(json.into_bytes()).unwrap(), expected);
    }

    #[test]
    fn matches_blade_escaping() {
        let mut html = Html::new();
        html.escaped("<a href='x'>&\"</a>");
        assert_eq!(String::from_utf8(html.into_bytes()).unwrap(), "&lt;a href=&#039;x&#039;&gt;&amp;&quot;&lt;/a&gt;");
    }
}
