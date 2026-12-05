#!/usr/bin/env python3
"""
WAFFRLI — builds database/seeders/Real/data/hama/catalog.json from an
OpenStreetMap snapshot (database/seeders/Real/data/hama/osm-snapshot.json).

Nothing is invented. Every store is an OSM object inside the verified Hama
city boundary, with its OSM name, position, address and tags. Where OSM has
no English name, an English name is TRANSLITERATED and marked
"name_en_source": "transliteration". Phones and opening hours are copied only
when OSM has them. Products, prices and photos are not in OSM: the catalog
lists them as missing.

Run from backend/:  python3 -I scripts/catalog/build_hama_catalog.py
Refreshing the snapshot (network, Nominatim, 1 request / 2.5 s) is
documented in docs/catalog/hama-real-catalog.md.
"""
import json, math, re, unicodedata, sys, os

ROOT = os.path.join(os.path.dirname(__file__), "..", "..", "database", "seeders", "Real", "data", "hama")
snapshot = json.load(open(os.path.join(ROOT, "osm-snapshot.json"), encoding="utf-8"))
geo = snapshot["geography"]
BOUNDARY = geo["boundary"]

CATEGORIES = {  # slug => ar, en, sort
    "hama-grills": ("مشاوي", "Grills", 1),
    "hama-pizza-fast-food": ("بيتزا ووجبات سريعة", "Pizza & fast food", 2),
    "hama-restaurants": ("مطاعم", "Restaurants", 3),
    "hama-sweets-bakeries": ("حلويات ومخابز", "Sweets & bakeries", 4),
    "hama-cafes-juices": ("مقاهي وعصائر", "Cafés & juices", 5),
    "hama-supermarkets": ("سوبرماركت وبقاليات", "Supermarkets & groceries", 6),
    "hama-pharmacies": ("صيدليات", "Pharmacies", 7),
}

BIDI = re.compile("[‎‏‪-‮⁦-⁩]")
def clean(s):
    return re.sub(r"\s+", " ", BIDI.sub("", s or "")).strip()

def inside(lng, lat, poly):
    c = False
    for i in range(len(poly) - 1):
        (x1, y1), (x2, y2) = poly[i], poly[i + 1]
        if (y1 > lat) != (y2 > lat) and lng < (x2 - x1) * (lat - y1) / (y2 - y1) + x1:
            c = not c
    return c

def metres(a, b):
    dy = (a[0] - b[0]) * 111320
    dx = (a[1] - b[1]) * 111320 * math.cos(math.radians(a[0]))
    return math.hypot(dx, dy)

# ---------------------------------------------------------------- names
GENERIC = {  # Arabic word (without a leading و / ال / لل) -> English category word
    "سوبرماركت": "Supermarket", "ماركت": "Market", "مطعم": "Restaurant", "مطاعم": "Restaurants",
    "صيدلية": "Pharmacy", "صيدليه": "Pharmacy", "مخبز": "Bakery", "افران": "Bakeries", "أفران": "Bakeries",
    "حلويات": "Sweets", "بقالية": "Grocery", "بقالة": "Grocery", "مشاوي": "Grills", "مشويات": "Grills",
    "كافتيريا": "Cafeteria", "كافيتيريا": "Cafeteria", "مقهى": "Café", "كافيه": "Café", "قهوة": "Coffee",
    "عصائر": "Juices", "عصير": "Juice", "كوكتيل": "Cocktails", "بيتزا": "Pizza", "شاورما": "Shawarma",
    "فلافل": "Falafel", "فروج": "Chicken", "دجاج": "Chicken", "كبة": "Kibbeh", "قصابة": "Butcher",
    "خضار": "Vegetables", "فواكه": "Fruits", "معجنات": "Pastries", "اجبان": "Cheese", "أجبان": "Cheese",
    "مندي": "Mandi", "مجبوس": "Majboos", "سوبر": "", "ميني": "Mini", "الآلي": "", "آلي": "",
    "السياحية": "", "السياحي": "",
}
PLACE = {"دوار": "Roundabout", "جسر": "Bridge", "ساحة": "Square", "سوق": "Souq", "حي": "", "شارع": "Street", "طريق": "Road"}
KNOWN = {  # common words written the usual way in English
    "ابو": "Abu", "أبو": "Abu", "ابن": "Ibn", "بن": "Bin", "عبد": "Abd", "محمد": "Mohammad", "احمد": "Ahmad", "أحمد": "Ahmad", "علي": "Ali",
    "عمر": "Omar", "عمار": "Ammar", "حسن": "Hassan", "حسين": "Hussein", "خالد": "Khaled", "يوسف": "Youssef",
    "الشام": "Al-Sham", "الشامي": "Al-Shami", "حماة": "Hama", "حماه": "Hama", "السلطان": "Al-Sultan",
    "الزهراء": "Al-Zahraa", "الرحمة": "Al-Rahma", "الهدى": "Al-Huda", "النور": "Al-Nour", "الامين": "Al-Amin",
    "الأمين": "Al-Amin", "الصفا": "Al-Safa", "الشفاء": "Al-Shifa", "الحياة": "Al-Hayat", "السلام": "Al-Salam",
    "الأمل": "Al-Amal", "الامل": "Al-Amal", "النواعير": "Al-Nawaeer", "العاصي": "Al-Assi", "لبنان": "Lebanon",
    "الحجازي": "Al-Hijazi", "حجازي": "Hijazi", "الجلاء": "Al-Jalaa", "القلعة": "Al-Qalaa", "الكيلاني": "Al-Kilani",
}
LETTERS = {
    "ا": "a", "أ": "a", "إ": "i", "آ": "aa", "ب": "b", "ت": "t", "ث": "th", "ج": "j", "ح": "h", "خ": "kh",
    "د": "d", "ذ": "dh", "ر": "r", "ز": "z", "س": "s", "ش": "sh", "ص": "s", "ض": "d", "ط": "t", "ظ": "z",
    "ع": "a", "غ": "gh", "ف": "f", "ق": "q", "ك": "k", "ل": "l", "م": "m", "ن": "n", "ه": "h", "ة": "a",
    "و": "o", "ي": "i", "ى": "a", "ء": "", "ئ": "e", "ؤ": "o", "ـ": "", "ّ": "", "َ": "", "ُ": "", "ِ": "", "ْ": "",
}
VOWELS = set("aeiou")
def translit_word(w):
    if re.fullmatch(r"[\x00-\x7f]+", w):
        return w
    if w in KNOWN:
        return KNOWN[w]
    if (w.startswith("ابو") or w.startswith("أبو")) and len(w) > 3:
        return "Abu " + translit_word(w[3:])
    prefix = ""
    if w.startswith("ال") and len(w) > 3:
        if "ال" + w[2:] in KNOWN: return KNOWN["ال" + w[2:]]
        prefix, w = "Al-", w[2:]
    out = ""
    for i, ch in enumerate(w):
        if ch == "و" and i == 0: out += "w"
        elif ch == "ي" and i == 0: out += "y"
        elif ch == "ي" and i == len(w) - 1: out += "i"
        else: out += LETTERS.get(ch, ch)
    # Arabic omits short vowels: open a leading consonant cluster ("sltan" -> "saltan").
    if len(out) > 2 and out[0] not in VOWELS and out[1] not in VOWELS and out[:2] not in ("sh", "kh", "th", "gh", "dh"):
        out = out[0] + "a" + out[1:]
    out = re.sub(r"(.)\1{2,}", r"\1\1", out)
    return prefix + out[:1].upper() + out[1:]

def bare(w):
    """Strip a leading و / لل / ال (and وال / ولل) to find the dictionary word."""
    for p in ("وال", "ولل", "و", "لل", "ال"):
        if w.startswith(p) and len(w) > len(p) + 1 and w[len(p):] in GENERIC:
            return w[len(p):]
    return w

def english(ar, place=False):
    """Proper words first (transliterated), then the category words: "مطعم ومشاوي ابو عمر" -> "Abu Omar Restaurant & Grills"."""
    words = [w for w in re.split(r"[\s/]+", clean(ar)) if w and w != "و"]
    proper, kinds = [], []
    for w in words:
        if place and w in PLACE:
            if PLACE[w]: kinds.append(PLACE[w])
            continue
        b = bare(w)
        if b in GENERIC:
            if GENERIC[b] and GENERIC[b] not in kinds: kinds.append(GENERIC[b])
        else:
            proper.append(translit_word(w[1:] if w.startswith("و") and len(w) > 3 and bare(w[1:]) in GENERIC else w))
    name = " ".join(proper)
    if kinds:
        name = (name + " " if name else "") + " & ".join(kinds) if not place else (name + " " + " ".join(kinds)).strip()
    return re.sub(r"\s+", " ", name).strip()

def slugify(s):
    s = unicodedata.normalize("NFKD", s).encode("ascii", "ignore").decode()
    return re.sub(r"-+", "-", re.sub(r"[^a-z0-9]+", "-", s.lower())).strip("-")[:60]

# ---------------------------------------------------------------- classification
KEYWORDS = [
    ("hama-grills", r"مشاوي|مشويات|شواء|فروج|بروستد|دجاج"),
    ("hama-pizza-fast-food", r"بيتزا|شاورما|فلافل|برغر|بركر|سناك|وجبات|كريب"),
    ("hama-sweets-bakeries", r"حلويات|بوظة|مخبز|افران|أفران|فرن|معجنات|فطائر|كاتو"),
    ("hama-cafes-juices", r"عصير|عصائر|كوكتيل|مقهى|كافيه|كافتيريا|كافيتيريا|قهوة"),
]
TAG_CATEGORY = {
    ("amenity", "restaurant"): "hama-restaurants", ("amenity", "fast_food"): "hama-pizza-fast-food",
    ("amenity", "cafe"): "hama-cafes-juices", ("amenity", "ice_cream"): "hama-sweets-bakeries",
    ("amenity", "pharmacy"): "hama-pharmacies", ("shop", "bakery"): "hama-sweets-bakeries",
    ("shop", "supermarket"): "hama-supermarkets", ("shop", "greengrocer"): "hama-supermarkets",
    ("shop", "butcher"): "hama-supermarkets",
}
def categories(cls, typ, name, cuisine):
    base = TAG_CATEGORY[(cls, typ)]
    if base in ("hama-pharmacies", "hama-supermarkets"):
        return [base]
    found = [slug for slug, rx in KEYWORDS if re.search(r"(?:^|\s)(?:و)?(?:ال|لل)?(?:" + rx + r")(?:\s|$)", name)]
    if cuisine and re.search("pizza|burger", cuisine): found.append("hama-pizza-fast-food")
    if cuisine and re.search("chicken|grill", cuisine): found.append("hama-grills")
    cats = list(dict.fromkeys(found or [base]))
    if base == "hama-restaurants" and "hama-restaurants" not in cats and not found:
        cats.append(base)
    return cats

# ---------------------------------------------------------------- hours / phone
DAYS = {"Su": 0, "Mo": 1, "Tu": 2, "We": 3, "Th": 4, "Fr": 5, "Sa": 6}
def day_range(a, b):
    out, d = [], DAYS[a]
    while True:
        out.append(d)
        if d == DAYS[b]: return out
        d = (d + 1) % 7
def hours(value):
    """OSM opening_hours -> [[days], opens, closes]; None when the value is not unambiguous."""
    if not value: return None
    v = value.strip()
    if v == "24/7": return [[list(range(7)), "00:00:00", "23:59:59"]]
    m = re.fullmatch(r"(Mo|Tu|We|Th|Fr|Sa|Su)-(Mo|Tu|We|Th|Fr|Sa|Su) (\d\d):(\d\d)-(\d\d):(\d\d)", v)
    if m:
        closes = "23:59:59" if m[5] == "24" else f"{m[5]}:{m[6]}:00"
        return [[day_range(m[1], m[2]), f"{m[3]}:{m[4]}:00", closes]]
    return None
def phone(value):
    if not value: return None
    v = re.sub(r"[\s\-()]", "", value.split(";")[0])
    if re.fullmatch(r"\+963\d{8,9}", v): return v
    if re.fullmatch(r"0\d{9}", v): return "+963" + v[1:]
    if re.fullmatch(r"\d{7}", v): return "+96333" + v  # Hama landline, area code 033
    return None

# ---------------------------------------------------------------- build
cand, skipped = [], []
for key, r in snapshot["objects"].items():
    nd = r.get("namedetails") or {}
    et = r.get("extratags") or {}
    name = clean(nd.get("name:ar") or nd.get("name") or "").strip(" -.,_|")
    lat, lng = float(r["lat"]), float(r["lon"])
    if len(re.findall(r"[\u0600-\u06ffA-Za-z]", name)) < 2 or not inside(lng, lat, BOUNDARY):
        skipped.append({"osm": f"{r['osm_type']}/{r['osm_id']}", "reason": "no usable name" if inside(lng, lat, BOUNDARY) else "outside the city boundary"})
        continue
    en_osm = clean(nd.get("name:en") or "")
    if not en_osm and re.fullmatch(r"[\x00-\x7f ]+", name): en_osm = name
    # a mixed "Latin ... Arabic" OSM name: keep the Arabic part for Arabic
    if re.search("[؀-ۿ]", name) and re.search("[A-Za-z]{3,}", name):
        latin = clean(re.sub("[؀-ۿ]+", " ", name)); arabic = clean(re.sub("[A-Za-z0-9]+", " ", name))
        en_osm = en_osm or latin; name = arabic or name
    name = name.strip(" -.,_|"); en_osm = en_osm.strip(" -.,_|")
    a_ar, a_en = r["address_ar"], r["address"]
    road_ar, road_en = clean(a_ar.get("road")), clean(a_en.get("road"))
    hood_ar = clean(a_ar.get("neighbourhood") or a_ar.get("suburb") or a_ar.get("quarter") or "")
    hood_en = clean(a_en.get("neighbourhood") or a_en.get("suburb") or a_en.get("quarter") or "")
    if re.fullmatch(r"\d+", road_ar or ""): road_ar = f"شارع {road_ar}"
    if re.fullmatch(r"\d+", road_en or ""): road_en = f"Street {road_en}"
    if road_en and re.search("[؀-ۿ]", road_en): road_en = english(road_en.replace("شارع", "").replace("طريق", "").strip()) + (" Street" if "شارع" in road_en else " Road" if "طريق" in road_en else "")
    if hood_en and re.search("[؀-ۿ]", hood_en): hood_en = english(hood_en)
    cats = categories(r["category"], r["type"], name, et.get("cuisine"))
    cand.append({
        "key": key, "osm": f"{r['osm_type']}/{r['osm_id']}", "tag": f"{r['category']}={r['type']}",
        "name_ar": name, "name_en": en_osm or english(name), "name_en_source": "osm" if en_osm else "transliteration",
        "categories": cats, "lat": round(lat, 7), "lng": round(lng, 7),
        "address_ar": "، ".join(x for x in [road_ar, hood_ar, "حماة"] if x),
        "address_en": ", ".join(x for x in [road_en, hood_en, "Hama"] if x),
        "neighbourhood_ar": hood_ar or None, "neighbourhood_en": hood_en or None,
        "phone": phone(et.get("phone") or et.get("contact:phone")),
        "website": et.get("website") or et.get("contact:website") or et.get("contact:facebook"),
        "opening_hours_osm": et.get("opening_hours"), "opening_hours": hours(et.get("opening_hours")),
        "cuisine_osm": et.get("cuisine"), "tags_count": len(et),
    })

# de-duplicate: same Arabic name within 80 m (e.g. a node and a building way)
cand.sort(key=lambda s: (-s["tags_count"], s["key"]))
stores, dropped = [], []
for s in cand:
    norm = re.sub(r"[أإآ]", "ا", s["name_ar"]).replace("ة", "ه")
    dup = next((t for t in stores if re.sub(r"[أإآ]", "ا", t["name_ar"]).replace("ة", "ه") == norm and metres((t["lat"], t["lng"]), (s["lat"], s["lng"])) < 80), None)
    if dup: dropped.append({"osm": s["osm"], "duplicate_of": dup["osm"], "name": s["name_ar"]}); continue
    stores.append(s)

used = set()
for s in sorted(stores, key=lambda s: s["key"]):
    base = slugify(s["name_en"]) or "store"
    slug = f"hama-{base}-{s['key'].lower()}"
    assert slug not in used; used.add(slug); s["slug"] = slug
    cat_ar = CATEGORIES[s["categories"][0]][0]; cat_en = CATEGORIES[s["categories"][0]][1].lower()
    where_ar = f" في {s['neighbourhood_ar']}" if s["neighbourhood_ar"] else ""
    where_en = f" in {s['neighbourhood_en']}" if s["neighbourhood_en"] else ""
    s["description_ar"] = f"{cat_ar}{where_ar}، حماة."
    s["description_en"] = f"{CATEGORIES[s['categories'][0]][1]}{where_en}, Hama."
    s["images"] = []          # no photo with usage rights was found (see report)
    s["products"] = []        # no published menu or prices were found (see report)
    del s["tags_count"]

stores.sort(key=lambda s: (CATEGORIES[s["categories"][0]][2], s["name_ar"]))
out = {
    "version": 1,
    "generated_from": "osm-snapshot.json",
    "source": snapshot["source"],
    "geography": geo,
    "store_categories": [{"slug": k, "ar": v[0], "en": v[1], "sort_order": v[2]} for k, v in CATEGORIES.items()],
    "stores": stores,
    "duplicates_dropped": dropped,
    "skipped": skipped,
}
json.dump(out, open(os.path.join(ROOT, "catalog.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
from collections import Counter
print(len(stores), "stores;", len(dropped), "duplicates dropped;", len(skipped), "skipped;", Counter(s["categories"][0] for s in stores), file=sys.stderr)
