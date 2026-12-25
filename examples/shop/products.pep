pub enum Kind { Food, Thing }
pub struct Product { name: string, kind: Kind, cents: int, left: int }

pub fn all(): map<string, Product> {
    [
        "tea": Product { name: "tea", kind: Kind.Food, cents: 450, left: 10 },
        "cup": Product { name: "cup", kind: Kind.Thing, cents: 1200, left: 3 },
    ]
}

// In percent.
pub fn tax(kind: Kind): int {
    match kind {
        Food -> 7
        Thing -> 19
    }
}

test "every product is there under its name" {
    for name, product in all() { assert product.name == name }
}
