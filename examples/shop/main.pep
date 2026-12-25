// A program of several files. Run it, and run the tests of all its files:
//
//     pep run examples/shop/main.pep
//     pep test examples/shop

use "orders"
use "products"
use "show/money"

let stock = products.all()
for wanted in ["2 tea", "9 cup", "1 whale", "3 tea"] {
    let order = orders.read(wanted, stock) catch {
        orders.Refused { problem } -> {
            print("{wanted}: {problem}")
            continue
        }
    }
    print("{wanted}: {money.text(orders.total(order))}")
}
