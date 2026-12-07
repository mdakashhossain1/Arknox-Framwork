use std::cell::RefCell;
use std::cmp::Ordering;
use std::rc::Rc;

use regex::bytes::Regex;

use crate::value::{compare, fallback, sign_of, to_float, to_int, to_num, to_str, Arr, Class, Key, Num, V, R};

fn arg_str(v: &V) -> R<Rc<[u8]>> {
    match v {
        V::Arr(_) | V::Obj(_) | V::Date(_) => fallback("string argument of the wrong type"),
        other => to_str(other),
    }
}

fn arg_int(v: &V) -> R<i64> {
    match v {
        V::Int(i) => Ok(*i),
        V::Bool(b) => Ok(*b as i64),
        V::Null => fallback("null passed to an int parameter"),
        V::Float(f) if f.fract() == 0.0 => to_int(v),
        V::Str(s) => match crate::value::numeric_str(s) {
            Some(Num::I(i)) => Ok(i),
            _ => fallback("non-integer string passed to an int parameter"),
        },
        _ => fallback("int parameter of the wrong type"),
    }
}

pub fn count(v: &V) -> R<V> {
    match v {
        V::Arr(a) => Ok(V::Int(a.len() as i64)),
        V::Obj(o) if o.class == Class::Collection => Ok(V::Int(o.props.borrow().len() as i64)),
        _ => fallback("count() of a non-countable value"),
    }
}

pub fn strlen(v: &V) -> R<V> {
    if let V::Str(s) = v {
        return Ok(V::Int(s.len() as i64));
    }
    Ok(V::Int(arg_str(v)?.len() as i64))
}

pub fn mb_strlen(v: &V) -> R<V> {
    let s = arg_str(v)?;
    match std::str::from_utf8(&s) {
        Ok(text) => Ok(V::Int(text.chars().count() as i64)),
        Err(_) => fallback("mb_strlen of invalid UTF-8"),
    }
}

pub fn strtolower(v: &V) -> R<V> {
    let s = arg_str(v)?;
    if !s.iter().any(u8::is_ascii_uppercase) {
        return Ok(V::Str(s));
    }
    Ok(V::Str(Rc::from(s.to_ascii_lowercase())))
}

pub fn strtoupper(v: &V) -> R<V> {
    let s = arg_str(v)?;
    if !s.iter().any(u8::is_ascii_lowercase) {
        return Ok(V::Str(s));
    }
    Ok(V::Str(Rc::from(s.to_ascii_uppercase())))
}

pub fn ucfirst(v: &V) -> R<V> {
    let mut s = arg_str(v)?.to_vec();
    if let Some(c) = s.first_mut() {
        c.make_ascii_uppercase();
    }
    Ok(V::Str(Rc::from(s)))
}

pub fn lcfirst(v: &V) -> R<V> {
    let mut s = arg_str(v)?.to_vec();
    if let Some(c) = s.first_mut() {
        c.make_ascii_lowercase();
    }
    Ok(V::Str(Rc::from(s)))
}

const TRIM: &[u8] = b" \t\n\r\0\x0B";

pub fn trim(v: &V) -> R<V> {
    let s = arg_str(v)?;
    let start = s.iter().position(|c| !TRIM.contains(c)).unwrap_or(s.len());
    let end = s.iter().rposition(|c| !TRIM.contains(c)).map_or(start, |e| e + 1);
    Ok(V::bytes(&s[start..end.max(start)]))
}

pub fn ltrim(v: &V) -> R<V> {
    let s = arg_str(v)?;
    let start = s.iter().position(|c| !TRIM.contains(c)).unwrap_or(s.len());
    Ok(V::bytes(&s[start..]))
}

pub fn rtrim(v: &V) -> R<V> {
    let s = arg_str(v)?;
    let end = s.iter().rposition(|c| !TRIM.contains(c)).map_or(0, |e| e + 1);
    Ok(V::bytes(&s[..end]))
}

pub fn str_repeat(v: &V, times: &V) -> R<V> {
    let times = arg_int(times)?;
    if times < 0 {
        return fallback("str_repeat with a negative count");
    }
    let s = arg_str(v)?;
    if s.len().saturating_mul(times as usize) > 64 << 20 {
        return fallback("str_repeat result too large");
    }
    Ok(V::Str(Rc::from(s.repeat(times as usize))))
}

pub fn implode(glue: &V, pieces: &V) -> R<V> {
    let (glue, pieces) = match (glue, pieces) {
        (V::Arr(_), g) => (arg_str(g)?, glue),
        (g, p) => (arg_str(g)?, p),
    };
    let items = crate::value::iterable(pieces)?;
    let mut out = Vec::new();
    for (i, v) in items.values().enumerate() {
        if i > 0 {
            out.extend_from_slice(&glue);
        }
        out.extend_from_slice(&arg_str(v)?);
    }
    Ok(V::Str(Rc::from(out)))
}

pub fn explode(separator: &V, subject: &V) -> R<V> {
    let sep = arg_str(separator)?;
    if sep.is_empty() {
        return fallback("explode with an empty separator");
    }
    let s = arg_str(subject)?;
    let mut parts = Vec::new();
    let mut start = 0;
    let mut i = 0;
    while i + sep.len() <= s.len() {
        if s[i..i + sep.len()] == sep[..] {
            parts.push(V::bytes(&s[start..i]));
            i += sep.len();
            start = i;
        } else {
            i += 1;
        }
    }
    parts.push(V::bytes(&s[start..]));
    Ok(V::arr(Arr::from_list(parts)))
}

fn contains(hay: &[u8], needle: &[u8]) -> bool {
    needle.is_empty() || hay.windows(needle.len()).any(|w| w == needle)
}

pub fn str_contains(h: &V, n: &V) -> R<V> {
    Ok(V::Bool(contains(&arg_str(h)?, &arg_str(n)?)))
}

pub fn str_starts_with(h: &V, n: &V) -> R<V> {
    Ok(V::Bool(arg_str(h)?.starts_with(&arg_str(n)?)))
}

pub fn str_ends_with(h: &V, n: &V) -> R<V> {
    Ok(V::Bool(arg_str(h)?.ends_with(&arg_str(n)?)))
}

pub fn str_replace(search: &V, replace: &V, subject: &V) -> R<V> {
    let (search, replace, s) = (arg_str(search)?, arg_str(replace)?, arg_str(subject)?);
    if search.is_empty() {
        return Ok(V::Str(s));
    }
    let mut out = Vec::with_capacity(s.len());
    let mut i = 0;
    while i < s.len() {
        if s[i..].starts_with(&search) {
            out.extend_from_slice(&replace);
            i += search.len();
        } else {
            out.push(s[i]);
            i += 1;
        }
    }
    Ok(V::Str(Rc::from(out)))
}

pub fn substr(v: &V, offset: &V, length: Option<&V>) -> R<V> {
    let s = arg_str(v)?;
    let len = s.len() as i64;
    let mut start = arg_int(offset)?;
    if start < 0 {
        start = (len + start).max(0);
    }
    if start > len {
        return Ok(V::str(""));
    }
    let end = match length {
        None | Some(V::Null) => len,
        Some(l) => {
            let l = arg_int(l)?;
            if l < 0 {
                (len + l).max(start)
            } else {
                (start + l).min(len)
            }
        }
    };
    Ok(V::bytes(&s[start as usize..end.max(start) as usize]))
}

pub fn strrev(v: &V) -> R<V> {
    let mut s = arg_str(v)?.to_vec();
    s.reverse();
    Ok(V::Str(Rc::from(s)))
}

pub fn abs(v: &V) -> R<V> {
    Ok(match to_num(v)? {
        Num::I(i) => i.checked_abs().map_or(V::Float((i as f64).abs()), V::Int),
        Num::F(f) => V::Float(f.abs()),
    })
}

pub fn intdiv(a: &V, b: &V) -> R<V> {
    let (a, b) = (arg_int(a)?, arg_int(b)?);
    if b == 0 || (a == i64::MIN && b == -1) {
        return fallback("intdiv error");
    }
    Ok(V::Int(a / b))
}

pub fn floor(v: &V) -> R<V> {
    Ok(V::Float(to_float(v)?.floor()))
}

pub fn ceil(v: &V) -> R<V> {
    Ok(V::Float(to_float(v)?.ceil()))
}

pub fn max(args: &[V]) -> R<V> {
    extreme(args, Ordering::Greater)
}

pub fn min(args: &[V]) -> R<V> {
    extreme(args, Ordering::Less)
}

fn extreme(args: &[V], want: Ordering) -> R<V> {
    let owned;
    let items: Vec<&V> = if let [single] = args {
        owned = crate::value::iterable(single)?;
        owned.values().collect()
    } else {
        args.iter().collect()
    };
    let mut best = match items.first() {
        Some(v) => (*v).clone(),
        None => return fallback("max()/min() of an empty array"),
    };
    for v in &items[1..] {
        if compare(v, &best)? == want {
            best = (*v).clone();
        }
    }
    Ok(best)
}

pub fn array_keys(v: &V) -> R<V> {
    Ok(V::arr(Arr::from_list(v.as_arr()?.iter().map(|(k, _)| k.value()).collect())))
}

pub fn array_values(v: &V) -> R<V> {
    Ok(V::arr(Arr::from_list(v.as_arr()?.values().cloned().collect())))
}

pub fn array_sum(v: &V) -> R<V> {
    let mut total = V::Int(0);
    for item in v.as_arr()?.values() {
        total = crate::value::add(&total, item)?;
    }
    Ok(total)
}

pub fn array_key_exists(key: &V, arr: &V) -> R<V> {
    Ok(V::Bool(arr.as_arr()?.get(&Key::of(key)?).is_some()))
}

pub fn in_array(needle: &V, arr: &V, strict: bool) -> R<V> {
    for v in arr.as_arr()?.values() {
        let hit = if strict { crate::value::strict_eq(v, needle)? } else { crate::value::loose_eq(v, needle)? };
        if hit {
            return Ok(V::Bool(true));
        }
    }
    Ok(V::Bool(false))
}

pub fn array_merge(args: &[V]) -> R<V> {
    let mut out = Arr::new();
    for arg in args {
        for (k, v) in arg.as_arr()?.iter() {
            match k {
                Key::I(_) => out.push(v.clone())?,
                Key::S(_) => out.insert(k.clone(), v.clone()),
            }
        }
    }
    Ok(V::arr(out))
}

pub fn array_slice(v: &V, offset: &V, length: Option<&V>, preserve_keys: bool) -> R<V> {
    let arr = v.as_arr()?;
    let n = arr.len() as i64;
    let mut start = arg_int(offset)?;
    if start < 0 {
        start = (n + start).max(0);
    }
    start = start.min(n);
    let end = match length {
        None | Some(V::Null) => n,
        Some(l) => {
            let l = arg_int(l)?;
            if l < 0 {
                (n + l).max(start)
            } else {
                (start + l).min(n)
            }
        }
    };
    let mut out = Arr::new();
    for (k, v) in arr.iter().skip(start as usize).take((end - start).max(0) as usize) {
        match k {
            Key::I(_) if !preserve_keys => out.push(v.clone())?,
            _ => out.insert(k.clone(), v.clone()),
        }
    }
    Ok(V::arr(out))
}

pub fn array_reverse(v: &V, preserve_keys: bool) -> R<V> {
    let mut out = Arr::new();
    for (k, v) in v.as_arr()?.iter().rev() {
        match k {
            Key::I(_) if !preserve_keys => out.push(v.clone())?,
            _ => out.insert(k.clone(), v.clone()),
        }
    }
    Ok(V::arr(out))
}

pub fn array_key_first(v: &V) -> R<V> {
    Ok(v.as_arr()?.iter().next().map_or(V::Null, |(k, _)| k.value()))
}

pub fn array_key_last(v: &V) -> R<V> {
    Ok(v.as_arr()?.iter().next_back().map_or(V::Null, |(k, _)| k.value()))
}

pub fn range(start: &V, end: &V) -> R<V> {
    let (a, b) = match (start, end) {
        (V::Int(a), V::Int(b)) => (*a, *b),
        _ => return fallback("range() of non-integers"),
    };
    if (a - b).unsigned_abs() > 10_000_000 {
        return fallback("range() too large");
    }
    let values: Vec<V> = if a <= b { (a..=b).map(V::Int).collect() } else { (b..=a).rev().map(V::Int).collect() };
    Ok(V::arr(Arr::from_list(values)))
}

pub fn array_map(callback: impl Fn(&V) -> R<V>, v: &V) -> R<V> {
    let arr = v.as_arr()?;
    let mut out = Arr::with_capacity(arr.len());
    let list = arr.is_list();
    for (k, item) in arr.iter() {
        let mapped = callback(item)?;
        if list {
            out.push(mapped)?;
        } else {
            out.insert(k.clone(), mapped);
        }
    }
    Ok(V::arr(out))
}

pub fn array_filter(v: &V, callback: Option<&dyn Fn(&V) -> R<V>>) -> R<V> {
    let mut out = Arr::new();
    for (k, item) in v.as_arr()?.iter() {
        let keep = match callback {
            Some(f) => f(item)?.truthy(),
            None => item.truthy(),
        };
        if keep {
            out.insert(k.clone(), item.clone());
        }
    }
    Ok(V::arr(out))
}

fn sorted(entries: &mut [(Key, V)], cmp: impl Fn(&(Key, V), &(Key, V)) -> R<Ordering>) -> R<()> {
    let error = RefCell::new(None);
    entries.sort_by(|a, b| match cmp(a, b) {
        Ok(o) => o,
        Err(e) => {
            error.borrow_mut().get_or_insert(e);
            Ordering::Equal
        }
    });
    match error.into_inner() {
        Some(e) => Err(e),
        None => Ok(()),
    }
}

fn take(target: &mut V) -> R<Vec<(Key, V)>> {
    let arr = std::mem::replace(target.arr_mut()?, Arr::new());
    Ok(arr.entries())
}

fn key_cmp(a: &Key, b: &Key) -> R<Ordering> {
    match (a, b) {
        (Key::I(x), Key::I(y)) => Ok(x.cmp(y)),
        (Key::S(_), Key::S(_)) => compare(&a.value(), &b.value()),
        _ => fallback("sorting a mix of integer and string keys"),
    }
}

pub fn sort(target: &mut V, reverse: bool) -> R<V> {
    let mut e = take(target)?;
    sorted(&mut e, |a, b| if reverse { compare(&b.1, &a.1) } else { compare(&a.1, &b.1) })?;
    *target = V::arr(Arr::from_entries(e, true));
    Ok(V::Bool(true))
}

pub fn asort(target: &mut V, reverse: bool) -> R<V> {
    let mut e = take(target)?;
    sorted(&mut e, |a, b| if reverse { compare(&b.1, &a.1) } else { compare(&a.1, &b.1) })?;
    *target = V::arr(Arr::from_entries(e, false));
    Ok(V::Bool(true))
}

pub fn ksort(target: &mut V, reverse: bool) -> R<V> {
    let mut e = take(target)?;
    sorted(&mut e, |a, b| if reverse { key_cmp(&b.0, &a.0) } else { key_cmp(&a.0, &b.0) })?;
    *target = V::arr(Arr::from_entries(e, false));
    Ok(V::Bool(true))
}

pub fn usort(target: &mut V, callback: impl Fn(&V, &V) -> R<V>, keep_keys: bool) -> R<V> {
    let mut e = take(target)?;
    sorted(&mut e, |a, b| sign_of(&callback(&a.1, &b.1)?))?;
    *target = V::arr(Arr::from_entries(e, !keep_keys));
    Ok(V::Bool(true))
}

pub fn uksort(target: &mut V, callback: impl Fn(&V, &V) -> R<V>) -> R<V> {
    let mut e = take(target)?;
    sorted(&mut e, |a, b| sign_of(&callback(&a.0.value(), &b.0.value())?))?;
    *target = V::arr(Arr::from_entries(e, false));
    Ok(V::Bool(true))
}

pub fn preg_split(re: &Regex, subject: &V, no_empty: bool) -> R<V> {
    let s = arg_str(subject)?;
    let mut parts = Vec::new();
    let mut last = 0;
    for m in re.find_iter(&s) {
        if m.start() == m.end() {
            return fallback("preg_split with an empty match");
        }
        if !(no_empty && m.start() == last) {
            parts.push(V::bytes(&s[last..m.start()]));
        }
        last = m.end();
    }
    if !(no_empty && last == s.len()) {
        parts.push(V::bytes(&s[last..]));
    }
    Ok(V::arr(Arr::from_list(parts)))
}

/// `preg_split` for a pattern that is one single-byte class repeated with `+`, such as
/// `/[^a-z]+/`. `table` marks the delimiter bytes; PHP's PCRE filled it in at build time.
pub fn split_bytes(table: &[bool; 256], subject: &V, no_empty: bool) -> R<V> {
    let s = arg_str(subject)?;
    let mut parts = Vec::new();
    let (mut start, mut i, n) = (0, 0, s.len());
    while i < n {
        if table[s[i] as usize] {
            let mut end = i + 1;
            while end < n && table[s[end] as usize] {
                end += 1;
            }
            if !(no_empty && i == start) {
                parts.push(V::bytes(&s[start..i]));
            }
            start = end;
            i = end;
        } else {
            i += 1;
        }
    }
    if !(no_empty && start == n) {
        parts.push(V::bytes(&s[start..]));
    }
    Ok(V::arr(Arr::from_list(parts)))
}

pub fn preg_match(re: &Regex, subject: &V) -> R<V> {
    Ok(V::Int(re.is_match(&arg_str(subject)?) as i64))
}

pub fn preg_replace(re: &Regex, replacement: &V, subject: &V) -> R<V> {
    let replacement = arg_str(replacement)?;
    if replacement.iter().any(|c| *c == b'$' || *c == b'\\') {
        return fallback("preg_replace with backreferences");
    }
    let s = arg_str(subject)?;
    Ok(V::Str(Rc::from(re.replace_all(&s, &replacement[..]).into_owned())))
}

pub fn is_int(v: &V) -> V {
    V::Bool(matches!(v, V::Int(_)))
}

pub fn is_string(v: &V) -> V {
    V::Bool(matches!(v, V::Str(_)))
}

pub fn is_array(v: &V) -> V {
    V::Bool(matches!(v, V::Arr(_)))
}

pub fn is_numeric(v: &V) -> V {
    V::Bool(match v {
        V::Int(_) => true,
        V::Float(f) => !f.is_nan(),
        V::Str(s) => crate::value::numeric_str(s).is_some(),
        _ => false,
    })
}

pub fn round(v: &V, precision: Option<&V>) -> R<V> {
    if precision.is_some_and(|p| !matches!(p, V::Int(0))) {
        return fallback("round() with a precision");
    }
    let f = to_float(v)?;
    Ok(V::Float(f.round()))
}

pub fn json_encode(v: &V) -> R<V> {
    let mut out = Vec::new();
    crate::value::json_encode(v, &mut out)?;
    Ok(V::Str(Rc::from(out)))
}
