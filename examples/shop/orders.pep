use "products"

pub struct Order { product: products.Product, count: int }
pub error Refused { problem: string }

// "2 tea"
pub fn read(text: string, stock: map<string, products.Product>): Order fails Refused {
    let parts = text.split(" ")
    if parts.len != 2 { fail Refused { problem: "write it like 2 tea" } }
    let count = parts[0].toInt() ?? 0
    if count < 1 { fail Refused { problem: "how many is that?" } }
    let product = stock[parts[1]] ?? fail Refused { problem: "we do not sell that" }
    if product.left < count { fail Refused { problem: "only {product.left} left" } }
    Order { product: product, count: count }
}

pub fn total(order: Order): int {
    withTax(order.product.cents * order.count, products.tax(order.product.kind))
}

// Only this file needs it, so it has no `pub`.
fn withTax(cents: int, percent: int): int {
    (cents * (100 + percent) + 50) / 100
}

test "tax is rounded to the nearest cent" {
    assert withTax(100, 7) == 107
    assert withTax(50, 7) == 54
    assert withTax(8, 19) == 10
}

test "an order is read" {
    let order = read("2 tea", products.all())?
    assert order.count == 2
    assert total(order) == 963
}

test "what is wrong is said" {
    for text in ["tea", "x tea", "0 tea", "1 whale", "4 cup"] {
        let order = read(text, products.all()) catch {
            Refused { problem } -> {
                assert problem != ""
                continue
            }
        }
        assert order.count == 0
    }
}
