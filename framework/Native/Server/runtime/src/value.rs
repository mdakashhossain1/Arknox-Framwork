use std::cell::RefCell;
use std::cmp::Ordering;
use std::fmt;
use std::rc::Rc;

use ahash::RandomState;
use indexmap::IndexMap;

use crate::php::php_float;

pub type Bytes = Rc<[u8]>;

/// Raised when PHP would behave in a way the native runtime does not reproduce exactly
/// (a warning, an exception, an unsupported value). The request is then served by PHP.
#[derive(Debug)]
pub struct Fallback(pub String);

impl fmt::Display for Fallback {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "needs PHP: {}", self.0)
    }
}

impl std::error::Error for Fallback {}

pub type R<T> = std::result::Result<T, crate::Error>;

pub fn fallback<T>(reason: &str) -> R<T> {
    Err(Box::new(Fallback(reason.to_string())))
}

#[derive(Clone, PartialEq, Eq, Hash, Debug)]
pub enum Key {
    I(i64),
    S(Bytes),
}

impl Key {
    pub fn str(text: &str) -> Key {
        Key::from_bytes(text.as_bytes())
    }

    pub fn from_bytes(bytes: &[u8]) -> Key {
        match canonical_int(bytes) {
            Some(i) => Key::I(i),
            None => Key::S(Rc::from(bytes)),
        }
    }

    pub fn value(&self) -> V {
        match self {
            Key::I(i) => V::Int(*i),
            Key::S(s) => V::Str(s.clone()),
        }
    }

    pub fn of(value: &V) -> R<Key> {
        match value {
            V::Int(i) => Ok(Key::I(*i)),
            V::Str(s) => Ok(match canonical_int(s) {
                Some(i) => Key::I(i),
                None => Key::S(s.clone()),
            }),
            V::Bool(b) => Ok(Key::I(*b as i64)),
            V::Null => Ok(Key::S(Rc::from(&b""[..]))),
            _ => fallback("array key of this type"),
        }
    }
}

fn canonical_int(b: &[u8]) -> Option<i64> {
    let digits = b.strip_prefix(b"-").unwrap_or(b);
    if digits.is_empty() || digits.len() > 19 || !digits.iter().all(u8::is_ascii_digit) {
        return None;
    }
    if digits[0] == b'0' && (digits.len() > 1 || digits.len() != b.len()) {
        return None;
    }
    std::str::from_utf8(b).ok()?.parse().ok()
}

type Map = IndexMap<Key, V, RandomState>;

/// A PHP array. Like PHP's packed arrays, a list with keys 0..n is a plain Vec and turns
/// into an ordered hash map on the first write that breaks that shape.
#[derive(Clone)]
pub struct Arr {
    store: Store,
    next: i64,
}

#[derive(Clone)]
enum Store {
    List(Vec<V>),
    Map(Map),
}

impl Default for Arr {
    fn default() -> Self {
        Arr { store: Store::List(Vec::new()), next: 0 }
    }
}

pub enum Iter<'a> {
    List(std::iter::Enumerate<std::slice::Iter<'a, V>>),
    Map(indexmap::map::Iter<'a, Key, V>),
}

impl<'a> Iterator for Iter<'a> {
    type Item = (Key, &'a V);

    fn next(&mut self) -> Option<Self::Item> {
        match self {
            Iter::List(it) => it.next().map(|(i, v)| (Key::I(i as i64), v)),
            Iter::Map(it) => it.next().map(|(k, v)| (k.clone(), v)),
        }
    }

    fn size_hint(&self) -> (usize, Option<usize>) {
        match self {
            Iter::List(it) => it.size_hint(),
            Iter::Map(it) => it.size_hint(),
        }
    }
}

impl DoubleEndedIterator for Iter<'_> {
    fn next_back(&mut self) -> Option<Self::Item> {
        match self {
            Iter::List(it) => it.next_back().map(|(i, v)| (Key::I(i as i64), v)),
            Iter::Map(it) => it.next_back().map(|(k, v)| (k.clone(), v)),
        }
    }
}

impl ExactSizeIterator for Iter<'_> {}

impl Arr {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn with_capacity(n: usize) -> Self {
        Arr { store: Store::List(Vec::with_capacity(n)), next: 0 }
    }

    fn list_index(list: &[V], key: &Key) -> Option<usize> {
        match key {
            Key::I(i) if *i >= 0 && (*i as u64) < list.len() as u64 => Some(*i as usize),
            _ => None,
        }
    }

    fn map_mut(&mut self) -> &mut Map {
        if let Store::List(list) = &mut self.store {
            let mut map = Map::with_capacity_and_hasher(list.len() + 1, RandomState::new());
            for (i, v) in std::mem::take(list).into_iter().enumerate() {
                map.insert(Key::I(i as i64), v);
            }
            self.store = Store::Map(map);
        }
        match &mut self.store {
            Store::Map(map) => map,
            Store::List(_) => unreachable!(),
        }
    }

    fn bump(&mut self, key: &Key) {
        if let Key::I(i) = key {
            if *i >= self.next {
                self.next = i.saturating_add(1);
            }
        }
    }

    pub fn len(&self) -> usize {
        match &self.store {
            Store::List(list) => list.len(),
            Store::Map(map) => map.len(),
        }
    }

    pub fn is_empty(&self) -> bool {
        self.len() == 0
    }

    pub fn get(&self, key: &Key) -> Option<&V> {
        match &self.store {
            Store::List(list) => Self::list_index(list, key).map(|i| &list[i]),
            Store::Map(map) => map.get(key),
        }
    }

    pub fn get_mut(&mut self, key: &Key) -> Option<&mut V> {
        match &mut self.store {
            Store::List(list) => Self::list_index(list, key).map(|i| &mut list[i]),
            Store::Map(map) => map.get_mut(key),
        }
    }

    pub fn insert(&mut self, key: Key, value: V) {
        if let Store::List(list) = &mut self.store {
            if let Some(i) = Self::list_index(list, &key) {
                list[i] = value;
                return;
            }
            if key == Key::I(list.len() as i64) && self.next == list.len() as i64 {
                list.push(value);
                self.next += 1;
                return;
            }
        }
        self.bump(&key);
        self.map_mut().insert(key, value);
    }

    pub fn push(&mut self, value: V) -> R<()> {
        if let Store::List(list) = &mut self.store {
            if self.next == list.len() as i64 {
                list.push(value);
                self.next += 1;
                return Ok(());
            }
        }
        if self.next == i64::MAX && self.get(&Key::I(i64::MAX)).is_some() {
            return fallback("array is full");
        }
        let key = Key::I(self.next);
        self.insert(key, value);
        Ok(())
    }

    pub fn entry(&mut self, key: Key) -> &mut V {
        if let Store::List(list) = &self.store {
            if let Some(i) = Self::list_index(list, &key) {
                let Store::List(list) = &mut self.store else { unreachable!() };
                return &mut list[i];
            }
            if key == Key::I(list.len() as i64) && self.next == list.len() as i64 {
                self.next += 1;
                let Store::List(list) = &mut self.store else { unreachable!() };
                list.push(V::Null);
                return list.last_mut().unwrap();
            }
        }
        self.bump(&key);
        self.map_mut().entry(key).or_insert(V::Null)
    }

    pub fn remove(&mut self, key: &Key) {
        if self.get(key).is_some() {
            self.map_mut().shift_remove(key);
        }
    }

    pub fn iter(&self) -> Iter<'_> {
        match &self.store {
            Store::List(list) => Iter::List(list.iter().enumerate()),
            Store::Map(map) => Iter::Map(map.iter()),
        }
    }

    pub fn values(&self) -> impl DoubleEndedIterator<Item = &V> + ExactSizeIterator {
        match &self.store {
            Store::List(list) => either_values(list.iter(), None),
            Store::Map(map) => either_values([].iter(), Some(map.values())),
        }
    }

    pub fn is_list(&self) -> bool {
        match &self.store {
            Store::List(_) => true,
            Store::Map(map) => map.keys().enumerate().all(|(i, k)| *k == Key::I(i as i64)),
        }
    }

    pub fn from_list(values: Vec<V>) -> Self {
        let next = values.len() as i64;
        Arr { store: Store::List(values), next }
    }

    pub fn entries(self) -> Vec<(Key, V)> {
        match self.store {
            Store::List(list) => list.into_iter().enumerate().map(|(i, v)| (Key::I(i as i64), v)).collect(),
            Store::Map(map) => map.into_iter().collect(),
        }
    }

    pub fn from_entries(entries: Vec<(Key, V)>, reindex: bool) -> Self {
        if reindex {
            return Arr::from_list(entries.into_iter().map(|(_, v)| v).collect());
        }
        let mut arr = Arr::with_capacity(entries.len());
        for (key, value) in entries {
            arr.insert(key, value);
        }
        arr
    }
}

fn either_values<'a>(
    list: std::slice::Iter<'a, V>,
    map: Option<indexmap::map::Values<'a, Key, V>>,
) -> Values<'a> {
    match map {
        Some(map) => Values::Map(map),
        None => Values::List(list),
    }
}

pub enum Values<'a> {
    List(std::slice::Iter<'a, V>),
    Map(indexmap::map::Values<'a, Key, V>),
}

impl<'a> Iterator for Values<'a> {
    type Item = &'a V;

    fn next(&mut self) -> Option<&'a V> {
        match self {
            Values::List(it) => it.next(),
            Values::Map(it) => it.next(),
        }
    }

    fn size_hint(&self) -> (usize, Option<usize>) {
        match self {
            Values::List(it) => it.size_hint(),
            Values::Map(it) => it.size_hint(),
        }
    }
}

impl DoubleEndedIterator for Values<'_> {
    fn next_back(&mut self) -> Option<Self::Item> {
        match self {
            Values::List(it) => it.next_back(),
            Values::Map(it) => it.next_back(),
        }
    }
}

impl ExactSizeIterator for Values<'_> {}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Class {
    Std,
    Collection,
    Model(&'static Model),
}

/// What the runtime needs to know about an Eloquent model class to serialize its instances.
#[derive(PartialEq, Eq, Debug)]
pub struct Model {
    pub hidden: &'static [&'static str],
}

pub struct Obj {
    pub class: Class,
    pub props: RefCell<Arr>,
    /// A model's attributes as last loaded or saved, for Eloquent's dirty checking.
    pub original: RefCell<Arr>,
}

#[derive(Clone)]
pub enum V {
    Null,
    Bool(bool),
    Int(i64),
    Float(f64),
    Str(Bytes),
    Arr(Rc<Arr>),
    Obj(Rc<Obj>),
    /// A Carbon instance in UTC, as Unix microseconds.
    Date(i64),
}

impl V {
    pub fn str(text: &str) -> V {
        V::Str(Rc::from(text.as_bytes()))
    }

    pub fn bytes(bytes: &[u8]) -> V {
        V::Str(Rc::from(bytes))
    }

    pub fn arr(arr: Arr) -> V {
        V::Arr(Rc::new(arr))
    }

    pub fn empty_arr() -> V {
        V::Arr(Rc::new(Arr::new()))
    }

    pub fn object(class: Class, props: Arr) -> V {
        V::Obj(Rc::new(Obj { class, props: RefCell::new(props), original: RefCell::new(Arr::new()) }))
    }

    pub fn model(model: &'static Model, attributes: Arr) -> V {
        V::Obj(Rc::new(Obj { class: Class::Model(model), original: RefCell::new(attributes.clone()), props: RefCell::new(attributes) }))
    }

    pub fn type_name(&self) -> &'static str {
        match self {
            V::Null => "null",
            V::Bool(_) => "bool",
            V::Int(_) => "int",
            V::Float(_) => "float",
            V::Str(_) => "string",
            V::Arr(_) => "array",
            V::Obj(_) | V::Date(_) => "object",
        }
    }

    pub fn is_null(&self) -> bool {
        matches!(self, V::Null)
    }

    pub fn as_arr(&self) -> R<&Arr> {
        match self {
            V::Arr(a) => Ok(a),
            _ => fallback("expected an array"),
        }
    }

    /// Mutable access with PHP's auto-vivification: writing into null creates an array.
    pub fn arr_mut(&mut self) -> R<&mut Arr> {
        if self.is_null() {
            *self = V::empty_arr();
        }
        match self {
            V::Arr(a) => Ok(Rc::make_mut(a)),
            _ => fallback("cannot use this value as an array"),
        }
    }

    pub fn truthy(&self) -> bool {
        match self {
            V::Null => false,
            V::Bool(b) => *b,
            V::Int(i) => *i != 0,
            V::Float(f) => *f != 0.0,
            V::Str(s) => !(s.is_empty() || &s[..] == b"0"),
            V::Arr(a) => !a.is_empty(),
            V::Obj(_) | V::Date(_) => true,
        }
    }
}

pub enum Num {
    I(i64),
    F(f64),
}

/// PHP 8 numeric strings: optional surrounding whitespace, a sign, digits with an optional
/// fraction and exponent. Returns None for non-numeric and leading-numeric strings.
pub fn numeric_str(s: &[u8]) -> Option<Num> {
    let is_ws = |c: &u8| matches!(c, b' ' | b'\t' | b'\n' | b'\r' | 0x0b | 0x0c);
    let start = s.iter().position(|c| !is_ws(c))?;
    let end = s.iter().rposition(|c| !is_ws(c))? + 1;
    let t = &s[start..end];
    let mut i = 0;
    if i < t.len() && (t[i] == b'+' || t[i] == b'-') {
        i += 1;
    }
    let int_start = i;
    while i < t.len() && t[i].is_ascii_digit() {
        i += 1;
    }
    let int_digits = i - int_start;
    let mut is_float = false;
    if i < t.len() && t[i] == b'.' {
        is_float = true;
        i += 1;
        let frac_start = i;
        while i < t.len() && t[i].is_ascii_digit() {
            i += 1;
        }
        if int_digits == 0 && i == frac_start {
            return None;
        }
    } else if int_digits == 0 {
        return None;
    }
    if i < t.len() && (t[i] == b'e' || t[i] == b'E') {
        let mut j = i + 1;
        if j < t.len() && (t[j] == b'+' || t[j] == b'-') {
            j += 1;
        }
        let exp_start = j;
        while j < t.len() && t[j].is_ascii_digit() {
            j += 1;
        }
        if j > exp_start {
            is_float = true;
            i = j;
        }
    }
    if i != t.len() {
        return None;
    }
    let text = std::str::from_utf8(t).ok()?;
    if !is_float {
        if let Ok(v) = text.parse::<i64>() {
            return Some(Num::I(v));
        }
    }
    text.parse::<f64>().ok().map(Num::F)
}

pub fn to_num(v: &V) -> R<Num> {
    match v {
        V::Null => Ok(Num::I(0)),
        V::Bool(b) => Ok(Num::I(*b as i64)),
        V::Int(i) => Ok(Num::I(*i)),
        V::Float(f) => Ok(Num::F(*f)),
        V::Str(s) => match numeric_str(s) {
            Some(n) => Ok(n),
            None => fallback("arithmetic on a non-numeric string"),
        },
        _ => fallback("arithmetic on an array or object"),
    }
}

pub fn to_int(v: &V) -> R<i64> {
    match v {
        V::Null => Ok(0),
        V::Bool(b) => Ok(*b as i64),
        V::Int(i) => Ok(*i),
        V::Float(f) => float_to_int(*f),
        V::Str(s) => Ok(match leading_numeric(s) {
            Some(Num::I(i)) => i,
            Some(Num::F(f)) => float_to_int(f)?,
            None => 0,
        }),
        V::Arr(a) => Ok(!a.is_empty() as i64),
        _ => fallback("integer cast of an object"),
    }
}

fn float_to_int(f: f64) -> R<i64> {
    if f.is_finite() && f >= -9.2e18 && f <= 9.2e18 {
        Ok(f.trunc() as i64)
    } else {
        fallback("integer cast of an out-of-range float")
    }
}

fn leading_numeric(s: &[u8]) -> Option<Num> {
    let is_ws = |c: &u8| matches!(c, b' ' | b'\t' | b'\n' | b'\r' | 0x0b | 0x0c);
    let t = &s[s.iter().position(|c| !is_ws(c)).unwrap_or(s.len())..];
    let digits = |from: usize| from + t[from..].iter().take_while(|c| c.is_ascii_digit()).count();
    let mut i = usize::from(matches!(t.first(), Some(b'+' | b'-')));
    let int_end = digits(i);
    let mut end = int_end;
    let mut has_digits = int_end > i;
    if t.get(int_end) == Some(&b'.') {
        let frac_end = digits(int_end + 1);
        if frac_end > int_end + 1 || has_digits {
            end = frac_end;
            has_digits = true;
        }
    }
    if !has_digits {
        return None;
    }
    if matches!(t.get(end), Some(b'e' | b'E')) {
        i = end + 1 + usize::from(matches!(t.get(end + 1), Some(b'+' | b'-')));
        let exp_end = digits(i);
        if exp_end > i {
            end = exp_end;
        }
    }
    numeric_str(&t[..end])
}

pub fn to_float(v: &V) -> R<f64> {
    Ok(match to_num_cast(v)? {
        Num::I(i) => i as f64,
        Num::F(f) => f,
    })
}

fn to_num_cast(v: &V) -> R<Num> {
    match v {
        V::Str(s) => Ok(leading_numeric(s).unwrap_or(Num::I(0))),
        other => to_num(other),
    }
}

pub fn to_str(v: &V) -> R<Bytes> {
    match v {
        V::Str(s) => Ok(s.clone()),
        V::Null | V::Bool(false) => Ok(Rc::from(&b""[..])),
        V::Bool(true) => Ok(Rc::from(&b"1"[..])),
        V::Int(i) => Ok(Rc::from(i.to_string().as_bytes())),
        V::Float(f) => {
            if f.is_finite() && *f == f.trunc() && f.abs() < 1e15 && !(*f == 0.0 && f.is_sign_negative()) {
                Ok(Rc::from(format!("{}", *f as i64).as_bytes()))
            } else {
                fallback("string conversion of a fractional float")
            }
        }
        _ => fallback("string conversion of an array or object"),
    }
}


macro_rules! arith {
    ($name:ident, $checked:ident, $op:tt) => {
        pub fn $name(a: &V, b: &V) -> R<V> {
            Ok(match (to_num(a)?, to_num(b)?) {
                (Num::I(x), Num::I(y)) => match x.$checked(y) {
                    Some(r) => V::Int(r),
                    None => V::Float(x as f64 $op y as f64),
                },
                (Num::I(x), Num::F(y)) => V::Float(x as f64 $op y),
                (Num::F(x), Num::I(y)) => V::Float(x $op y as f64),
                (Num::F(x), Num::F(y)) => V::Float(x $op y),
            })
        }
    };
}

arith!(sub, checked_sub, -);
arith!(mul, checked_mul, *);

pub fn add(a: &V, b: &V) -> R<V> {
    if let (V::Int(x), V::Int(y)) = (a, b) {
        if let Some(r) = x.checked_add(*y) {
            return Ok(V::Int(r));
        }
    }
    if let (V::Arr(x), V::Arr(y)) = (a, b) {
        let mut out = (**x).clone();
        for (k, v) in y.iter() {
            if out.get(&k).is_none() {
                out.insert(k.clone(), v.clone());
            }
        }
        return Ok(V::arr(out));
    }
    Ok(match (to_num(a)?, to_num(b)?) {
        (Num::I(x), Num::I(y)) => match x.checked_add(y) {
            Some(r) => V::Int(r),
            None => V::Float(x as f64 + y as f64),
        },
        (Num::I(x), Num::F(y)) => V::Float(x as f64 + y),
        (Num::F(x), Num::I(y)) => V::Float(x + y as f64),
        (Num::F(x), Num::F(y)) => V::Float(x + y),
    })
}

pub fn div(a: &V, b: &V) -> R<V> {
    let (x, y) = (to_num(a)?, to_num(b)?);
    let zero = match &y {
        Num::I(0) => true,
        Num::F(f) => *f == 0.0,
        _ => false,
    };
    if zero {
        return fallback("division by zero");
    }
    Ok(match (x, y) {
        (Num::I(x), Num::I(y)) if x % y == 0 && !(x == i64::MIN && y == -1) => V::Int(x / y),
        (x, y) => {
            let f = |n: Num| match n {
                Num::I(i) => i as f64,
                Num::F(f) => f,
            };
            V::Float(f(x) / f(y))
        }
    })
}

pub fn rem(a: &V, b: &V) -> R<V> {
    let (x, y) = (int_operand(a)?, int_operand(b)?);
    if y == 0 {
        return fallback("modulo by zero");
    }
    if y == -1 {
        return Ok(V::Int(0));
    }
    Ok(V::Int(x % y))
}

fn int_operand(v: &V) -> R<i64> {
    match to_num(v)? {
        Num::I(i) => Ok(i),
        Num::F(f) if f.is_finite() && f == f.trunc() => float_to_int(f),
        Num::F(_) => fallback("implicit conversion of a fractional float to int"),
    }
}

pub fn neg(a: &V) -> R<V> {
    mul(a, &V::Int(-1))
}

/// `++`: null becomes 1, booleans do not change, non-numeric strings use PHP's string increment.
pub fn inc(v: &V) -> R<V> {
    match v {
        V::Null => Ok(V::Int(1)),
        V::Bool(_) => Ok(v.clone()),
        V::Str(s) if numeric_str(s).is_none() => fallback("string increment"),
        V::Int(_) | V::Float(_) | V::Str(_) => add(v, &V::Int(1)),
        _ => fallback("increment of an array or object"),
    }
}

pub fn dec(v: &V) -> R<V> {
    match v {
        V::Null | V::Bool(_) => Ok(v.clone()),
        V::Str(s) if numeric_str(s).is_none() => fallback("string decrement"),
        V::Int(_) | V::Float(_) | V::Str(_) => sub(v, &V::Int(1)),
        _ => fallback("decrement of an array or object"),
    }
}

pub fn concat(a: &V, b: &V) -> R<V> {
    let (x, y) = (to_str(a)?, to_str(b)?);
    let mut out = Vec::with_capacity(x.len() + y.len());
    out.extend_from_slice(&x);
    out.extend_from_slice(&y);
    Ok(V::Str(Rc::from(out)))
}

fn ord(i: i64) -> Ordering {
    i.cmp(&0)
}

fn float_cmp(x: f64, y: f64) -> R<Ordering> {
    x.partial_cmp(&y).map_or_else(|| fallback("comparison with NAN"), Ok)
}

fn num_cmp(x: Num, y: Num) -> R<Ordering> {
    match (x, y) {
        (Num::I(a), Num::I(b)) => Ok(a.cmp(&b)),
        (Num::I(a), Num::F(b)) => float_cmp(a as f64, b),
        (Num::F(a), Num::I(b)) => float_cmp(a, b as f64),
        (Num::F(a), Num::F(b)) => float_cmp(a, b),
    }
}

fn str_cmp(a: &[u8], b: &[u8]) -> R<Ordering> {
    match (numeric_str(a), numeric_str(b)) {
        (Some(x), Some(y)) => num_cmp(x, y),
        _ => Ok(a.cmp(b)),
    }
}

/// PHP 8 `<=>`. Arrays that cannot be compared (a key missing on the right) fall back.
pub fn compare(a: &V, b: &V) -> R<Ordering> {
    use V::*;
    match (a, b) {
        (Int(x), Int(y)) => Ok(x.cmp(y)),
        (Str(x), Str(y)) => str_cmp(x, y),
        (Bool(_), _) | (_, Bool(_)) | (Null, Int(_) | Float(_) | Arr(_)) | (Int(_) | Float(_) | Arr(_), Null) => {
            Ok(a.truthy().cmp(&b.truthy()))
        }
        (Null, Null) => Ok(Ordering::Equal),
        (Null, Str(y)) => Ok(b"".as_slice().cmp(y)),
        (Str(x), Null) => Ok(x[..].cmp(b"")),
        (Int(_) | Float(_), Int(_) | Float(_)) => num_cmp(to_num(a)?, to_num(b)?),
        (Int(_) | Float(_), Str(s)) => match numeric_str(s) {
            Some(n) => num_cmp(to_num(a)?, n),
            None => Ok(to_str(a)?[..].cmp(s)),
        },
        (Str(s), Int(_) | Float(_)) => match numeric_str(s) {
            Some(n) => num_cmp(n, to_num(b)?),
            None => Ok(s[..].cmp(&to_str(b)?)),
        },
        (Arr(x), Arr(y)) => {
            if x.len() != y.len() {
                return Ok(x.len().cmp(&y.len()));
            }
            for (k, v) in x.iter() {
                let Some(w) = y.get(&k) else {
                    return fallback("comparison of arrays with different keys");
                };
                let c = compare(v, w)?;
                if c != Ordering::Equal {
                    return Ok(c);
                }
            }
            Ok(Ordering::Equal)
        }
        (Arr(_), _) => Ok(Ordering::Greater),
        (_, Arr(_)) => Ok(Ordering::Less),
        _ => fallback("comparison of objects"),
    }
}

pub fn spaceship(a: &V, b: &V) -> R<V> {
    Ok(V::Int(match compare(a, b)? {
        Ordering::Less => -1,
        Ordering::Equal => 0,
        Ordering::Greater => 1,
    }))
}

pub fn loose_eq(a: &V, b: &V) -> R<bool> {
    Ok(compare(a, b)? == Ordering::Equal)
}

pub fn strict_eq(a: &V, b: &V) -> R<bool> {
    use V::*;
    Ok(match (a, b) {
        (Null, Null) => true,
        (Bool(x), Bool(y)) => x == y,
        (Int(x), Int(y)) => x == y,
        (Float(x), Float(y)) => x == y,
        (Str(x), Str(y)) => x == y,
        (Arr(x), Arr(y)) => {
            if x.len() != y.len() {
                return Ok(false);
            }
            for ((k1, v1), (k2, v2)) in x.iter().zip(y.iter()) {
                if k1 != k2 || !strict_eq(v1, v2)? {
                    return Ok(false);
                }
            }
            true
        }
        (Obj(x), Obj(y)) => Rc::ptr_eq(x, y),
        (Date(_), _) | (_, Date(_)) => return fallback("identity comparison of dates"),
        _ => false,
    })
}

pub fn lt(a: &V, b: &V) -> R<bool> {
    Ok(compare(a, b)? == Ordering::Less)
}

pub fn le(a: &V, b: &V) -> R<bool> {
    Ok(compare(a, b)? != Ordering::Greater)
}

pub fn gt(a: &V, b: &V) -> R<bool> {
    Ok(compare(b, a)? == Ordering::Less)
}

pub fn ge(a: &V, b: &V) -> R<bool> {
    Ok(compare(b, a)? != Ordering::Greater)
}

pub fn ord_int(o: Ordering) -> i64 {
    match o {
        Ordering::Less => -1,
        Ordering::Equal => 0,
        Ordering::Greater => 1,
    }
}

pub fn sign_of(v: &V) -> R<Ordering> {
    match v {
        V::Int(i) => Ok(ord(*i)),
        V::Float(f) => float_cmp(*f, 0.0),
        V::Bool(_) => fallback("comparison callback returned a bool"),
        other => Ok(ord(to_int(other)?)),
    }
}

/// Reads `$value[$key]`; a missing key is a warning in PHP, which Arknox turns into an exception.
pub fn dim(value: &V, key: &V) -> R<V> {
    match value {
        V::Arr(a) => match a.get(&Key::of(key)?) {
            Some(v) => Ok(v.clone()),
            None => fallback("undefined array key"),
        },
        V::Obj(o) if o.class == Class::Collection => match o.props.borrow().get(&Key::of(key)?) {
            Some(v) => Ok(v.clone()),
            None => fallback("undefined collection key"),
        },
        _ => fallback("array access on a non-array"),
    }
}

/// `$value[$key] ?? ...` and `isset($value[$key])`: missing keys and null are not errors.
pub fn dim_opt(value: &V, key: &V) -> R<Option<V>> {
    match value {
        V::Arr(a) => Ok(a.get(&Key::of(key)?).filter(|v| !v.is_null()).cloned()),
        V::Null => Ok(None),
        V::Obj(o) if o.class == Class::Collection => Ok(o.props.borrow().get(&Key::of(key)?).filter(|v| !v.is_null()).cloned()),
        _ => fallback("isset on a non-array"),
    }
}

pub fn prop(value: &V, name: &str) -> R<V> {
    match value {
        V::Obj(o) if matches!(o.class, Class::Std | Class::Model(_)) => match o.props.borrow().get(&Key::str(name)) {
            Some(v) => Ok(v.clone()),
            None => fallback("undefined property"),
        },
        _ => fallback("property access on a non-object"),
    }
}

pub fn prop_opt(value: &V, name: &str) -> R<Option<V>> {
    match value {
        V::Obj(o) if matches!(o.class, Class::Std | Class::Model(_)) => Ok(o.props.borrow().get(&Key::str(name)).filter(|v| !v.is_null()).cloned()),
        V::Null => Ok(None),
        _ => fallback("property access on a non-object"),
    }
}

/// Items of an array or a Collection, as `foreach` sees them.
pub fn iterable(value: &V) -> R<Rc<Arr>> {
    match value {
        V::Arr(a) => Ok(a.clone()),
        V::Obj(o) if o.class == Class::Collection => Ok(Rc::new(o.props.borrow().clone())),
        _ => fallback("foreach over a non-array"),
    }
}

pub fn json_encode(value: &V, out: &mut Vec<u8>) -> R<()> {
    json_value(value, out, 0)
}

fn json_value(value: &V, out: &mut Vec<u8>, depth: usize) -> R<()> {
    if depth > 512 {
        return fallback("JSON nesting too deep");
    }
    match value {
        V::Null => out.extend_from_slice(b"null"),
        V::Bool(b) => out.extend_from_slice(if *b { b"true" } else { b"false" }),
        V::Int(i) => out.extend_from_slice(i.to_string().as_bytes()),
        V::Float(f) => {
            if !f.is_finite() {
                return fallback("JSON encoding of INF or NAN");
            }
            out.extend_from_slice(php_float(*f).as_bytes());
        }
        V::Str(s) => json_string(s, out)?,
        V::Arr(a) => json_array(a, out, depth, false)?,
        V::Obj(o) => match o.class {
            Class::Model(model) if !model.hidden.is_empty() => {
                let props = o.props.borrow();
                let visible: Vec<(Key, V)> = props
                    .iter()
                    .filter(|(k, _)| !matches!(k, Key::S(s) if model.hidden.iter().any(|h| h.as_bytes() == &s[..])))
                    .map(|(k, v)| (k, v.clone()))
                    .collect();
                json_array(&Arr::from_entries(visible, false), out, depth, false)?
            }
            _ => json_array(&o.props.borrow(), out, depth, o.class == Class::Std)?,
        },
        V::Date(micros) => {
            out.push(b'"');
            out.extend_from_slice(date_json(*micros).as_bytes());
            out.push(b'"');
        }
    }
    Ok(())
}

fn json_array(a: &Arr, out: &mut Vec<u8>, depth: usize, force_object: bool) -> R<()> {
    if !force_object && a.is_list() {
        out.push(b'[');
        for (i, v) in a.values().enumerate() {
            if i > 0 {
                out.push(b',');
            }
            json_value(v, out, depth + 1)?;
        }
        out.push(b']');
        return Ok(());
    }
    out.push(b'{');
    for (i, (k, v)) in a.iter().enumerate() {
        if i > 0 {
            out.push(b',');
        }
        match k {
            Key::I(n) => {
                out.push(b'"');
                out.extend_from_slice(n.to_string().as_bytes());
                out.push(b'"');
            }
            Key::S(s) => json_string(&s, out)?,
        }
        out.push(b':');
        json_value(v, out, depth + 1)?;
    }
    out.push(b'}');
    Ok(())
}

pub fn json_string(s: &[u8], out: &mut Vec<u8>) -> R<()> {
    let Ok(text) = std::str::from_utf8(s) else {
        return fallback("JSON encoding of invalid UTF-8");
    };
    out.push(b'"');
    for ch in text.chars() {
        match ch {
            '"' => out.extend_from_slice(b"\\\""),
            '\\' => out.extend_from_slice(b"\\\\"),
            '/' => out.extend_from_slice(b"\\/"),
            '\n' => out.extend_from_slice(b"\\n"),
            '\r' => out.extend_from_slice(b"\\r"),
            '\t' => out.extend_from_slice(b"\\t"),
            '\u{8}' => out.extend_from_slice(b"\\b"),
            '\u{c}' => out.extend_from_slice(b"\\f"),
            c if (c as u32) < 0x20 || (c as u32) > 0x7e => {
                let mut units = [0u16; 2];
                for unit in c.encode_utf16(&mut units) {
                    out.extend_from_slice(format!("\\u{:04x}", unit).as_bytes());
                }
            }
            c => out.push(c as u8),
        }
    }
    out.push(b'"');
    Ok(())
}

pub fn now_micros() -> i64 {
    std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map_or(0, |d| d.as_micros() as i64)
}

fn civil(micros: i64) -> (i64, u32, u32, i64, i64, i64, i64) {
    let secs = micros.div_euclid(1_000_000);
    let frac = micros.rem_euclid(1_000_000);
    let days = secs.div_euclid(86_400);
    let rem = secs.rem_euclid(86_400);
    let z = days + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z - era * 146_097;
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let y = yoe + era * 400;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = (doy - (153 * mp + 2) / 5 + 1) as u32;
    let m = if mp < 10 { mp + 3 } else { mp - 9 } as u32;
    (if m <= 2 { y + 1 } else { y }, m, d, rem / 3600, rem % 3600 / 60, rem % 60, frac)
}

/// `Y-m-d H:i:s`, the format Laravel binds dates with.
pub fn date_sql(micros: i64) -> String {
    let (y, mo, d, h, mi, s, _) = civil(micros);
    format!("{y:04}-{mo:02}-{d:02} {h:02}:{mi:02}:{s:02}")
}

/// A `Y-m-d H:i:s` column value as UTC microseconds.
pub fn parse_date_sql(s: &[u8]) -> Option<i64> {
    if s.len() != 19 || s[4] != b'-' || s[7] != b'-' || s[10] != b' ' || s[13] != b':' || s[16] != b':' {
        return None;
    }
    let num = |a: usize, b: usize| -> Option<i64> {
        s[a..b].iter().try_fold(0i64, |n, c| c.is_ascii_digit().then(|| n * 10 + (c - b'0') as i64))
    };
    let (y, mo, d, h, mi, sec) = (num(0, 4)?, num(5, 7)?, num(8, 10)?, num(11, 13)?, num(14, 16)?, num(17, 19)?);
    let leap = (y % 4 == 0 && y % 100 != 0) || y % 400 == 0;
    let days_in_month = [31, if leap { 29 } else { 28 }, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    if !(1..=12).contains(&mo) || d < 1 || d > days_in_month[(mo - 1) as usize] || h > 23 || mi > 59 || sec > 59 {
        return None;
    }
    let (yy, mm) = if mo <= 2 { (y - 1, mo + 9) } else { (y, mo - 3) };
    let era = yy.div_euclid(400);
    let yoe = yy - era * 400;
    let doy = (153 * mm + 2) / 5 + d - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    let days = era * 146_097 + doe - 719_468;
    Some(((days * 86_400) + h * 3600 + mi * 60 + sec) * 1_000_000)
}

/// Carbon's `toJSON()`.
pub fn date_json(micros: i64) -> String {
    let (y, mo, d, h, mi, s, f) = civil(micros);
    format!("{y:04}-{mo:02}-{d:02}T{h:02}:{mi:02}:{s:02}.{f:06}Z")
}

/// Carbon's `toIso8601String()` in UTC.
pub fn date_iso(micros: i64) -> String {
    let (y, mo, d, h, mi, s, _) = civil(micros);
    format!("{y:04}-{mo:02}-{d:02}T{h:02}:{mi:02}:{s:02}+00:00")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keys_normalize_like_php() {
        assert_eq!(Key::str("5"), Key::I(5));
        assert_eq!(Key::str("-5"), Key::I(-5));
        assert!(matches!(Key::str("05"), Key::S(_)));
        assert!(matches!(Key::str("-0"), Key::S(_)));
        assert!(matches!(Key::str("9223372036854775808"), Key::S(_)));
    }

    #[test]
    fn arithmetic_and_comparison_follow_php_8() {
        assert!(matches!(add(&V::Int(i64::MAX), &V::Int(1)).unwrap(), V::Float(_)));
        assert!(matches!(div(&V::Int(6), &V::Int(3)).unwrap(), V::Int(2)));
        assert!(matches!(div(&V::Int(7), &V::Int(2)).unwrap(), V::Float(f) if f == 3.5));
        assert!(add(&V::str("abc"), &V::Int(1)).is_err());
        assert!(matches!(add(&V::str(" 5 "), &V::Int(1)).unwrap(), V::Int(6)));
        assert_eq!(compare(&V::str("10"), &V::str("9")).unwrap(), Ordering::Greater);
        assert_eq!(compare(&V::str("abc"), &V::str("abd")).unwrap(), Ordering::Less);
        assert_eq!(compare(&V::Int(0), &V::str("a")).unwrap(), Ordering::Less);
        assert_eq!(compare(&V::Null, &V::Bool(false)).unwrap(), Ordering::Equal);
        assert!(loose_eq(&V::str("1e1"), &V::str("10")).unwrap());
    }

    #[test]
    fn dates_format_like_carbon() {
        assert_eq!(date_sql(1_767_225_600_000_000), "2026-01-01 00:00:00");
        assert_eq!(date_json(1_767_225_600_123_456), "2026-01-01T00:00:00.123456Z");
    }
}
