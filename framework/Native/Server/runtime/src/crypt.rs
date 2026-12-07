use aes::cipher::{block_padding::Pkcs7, BlockDecryptMut, BlockEncryptMut, KeyIvInit};
use base64::engine::general_purpose::STANDARD as B64;
use base64::Engine;
use hmac::{Hmac, Mac};
use rand::RngCore;
use sha1::Sha1;
use sha2::Sha256;

type Aes256CbcEnc = cbc::Encryptor<aes::Aes256>;
type Aes256CbcDec = cbc::Decryptor<aes::Aes256>;

pub struct Encrypter {
    key: Vec<u8>,
    previous_keys: Vec<Vec<u8>>,
}

impl Encrypter {
    pub fn new(key: Vec<u8>, previous_keys: Vec<Vec<u8>>) -> Self {
        Self { key, previous_keys }
    }

    pub fn key(&self) -> &[u8] {
        &self.key
    }

    pub fn keys(&self) -> impl Iterator<Item = &[u8]> {
        std::iter::once(self.key.as_slice()).chain(self.previous_keys.iter().map(Vec::as_slice))
    }

    pub fn encrypt_string(&self, plain: &[u8]) -> String {
        let mut iv = [0u8; 16];
        rand::thread_rng().fill_bytes(&mut iv);

        let cipher = Aes256CbcEnc::new_from_slices(&self.key, &iv).expect("AES-256 key is 32 bytes");
        let value = B64.encode(cipher.encrypt_padded_vec_mut::<Pkcs7>(plain));
        let iv = B64.encode(iv);
        let mac = hex(&hmac_sha256(&self.key, iv.as_bytes(), value.as_bytes()));

        let json = format!(r#"{{"iv":"{iv}","value":"{value}","mac":"{mac}","tag":""}}"#);

        B64.encode(json)
    }

    pub fn decrypt_string(&self, payload: &str) -> Option<Vec<u8>> {
        let json = B64.decode(payload).ok()?;
        let parsed: serde_json::Value = serde_json::from_slice(&json).ok()?;

        let iv = parsed.get("iv")?.as_str()?;
        let value = parsed.get("value")?.as_str()?;
        let mac = parsed.get("mac")?.as_str()?;

        let iv_bytes = B64.decode(iv).ok()?;
        if iv_bytes.len() != 16 {
            return None;
        }

        let key = self.keys().find(|key| {
            let mut check = <Hmac<Sha256> as Mac>::new_from_slice(key).expect("HMAC accepts any key");
            check.update(iv.as_bytes());
            check.update(value.as_bytes());
            unhex(mac).is_some_and(|expected| check.verify_slice(&expected).is_ok())
        })?;

        let cipher = Aes256CbcDec::new_from_slices(key, &iv_bytes).ok()?;
        cipher.decrypt_padded_vec_mut::<Pkcs7>(&B64.decode(value).ok()?).ok()
    }

    /// The `hmac_sha1(name . "v2") . "|"` prefix that binds a cookie value to its cookie name.
    pub fn cookie_prefix(&self, cookie_name: &str, key: &[u8]) -> String {
        let mut mac = <Hmac<Sha1> as Mac>::new_from_slice(key).expect("HMAC accepts any key");
        mac.update(cookie_name.as_bytes());
        mac.update(b"v2");

        format!("{}|", hex(&mac.finalize().into_bytes()))
    }

    pub fn encrypt_cookie(&self, name: &str, value: &str) -> String {
        let plain = format!("{}{}", self.cookie_prefix(name, &self.key), value);

        self.encrypt_string(plain.as_bytes())
    }

    pub fn decrypt_cookie(&self, name: &str, raw: &str) -> Option<String> {
        let decoded = percent_encoding::percent_decode_str(raw).decode_utf8().ok()?;
        let plain = String::from_utf8(self.decrypt_string(&decoded)?).ok()?;

        self.keys()
            .map(|key| self.cookie_prefix(name, key))
            .find(|prefix| plain.starts_with(prefix.as_str()))
            .map(|prefix| plain[prefix.len()..].to_string())
    }
}

fn hmac_sha256(key: &[u8], a: &[u8], b: &[u8]) -> Vec<u8> {
    let mut mac = <Hmac<Sha256> as Mac>::new_from_slice(key).expect("HMAC accepts any key");
    mac.update(a);
    mac.update(b);
    mac.finalize().into_bytes().to_vec()
}

pub fn hex(bytes: &[u8]) -> String {
    const DIGITS: &[u8; 16] = b"0123456789abcdef";
    let mut out = String::with_capacity(bytes.len() * 2);
    for byte in bytes {
        out.push(DIGITS[(byte >> 4) as usize] as char);
        out.push(DIGITS[(byte & 0xf) as usize] as char);
    }
    out
}

fn unhex(text: &str) -> Option<Vec<u8>> {
    if text.len() % 2 != 0 {
        return None;
    }
    (0..text.len())
        .step_by(2)
        .map(|i| u8::from_str_radix(text.get(i..i + 2)?, 16).ok())
        .collect()
}

pub fn random_alnum(length: usize) -> String {
    const CHARS: &[u8] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";
    let mut rng = rand::thread_rng();
    let mut bytes = vec![0u8; length];
    rng.fill_bytes(&mut bytes);
    bytes.iter().map(|b| CHARS[(*b as usize) % CHARS.len()] as char).collect()
}
