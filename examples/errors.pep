error NotFound
error OutOfStock { name: string, left: int }

struct Product { name: string, stock: int }

fn find(products: list<Product>, name: string): Product fails NotFound {
    for product in products {
        if product.name == name { return product }
    }
    fail NotFound
}

fn take(products: list<Product>, name: string, count: int): int fails NotFound, OutOfStock {
    let product = find(products, name)?
    if product.stock < count {
        fail OutOfStock { name: product.name, left: product.stock }
    }
    product.stock - count
}

let products = [Product { name: "crab", stock: 3 }, Product { name: "reef", stock: 0 }]

for name in ["crab", "reef", "claw"] {
    let left = take(products, name, 2) catch {
        NotFound -> {
            print("There is no {name}")
            continue
        }
        OutOfStock { name: product, left } -> {
            print("Not enough {product}")
            left
        }
    }
    print("{left} left")
}
print(take(products, "reef", 1)?)
