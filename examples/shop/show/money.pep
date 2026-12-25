// 1234 is "12.34 EUR".
pub fn text(cents: int): string {
    let rest = cents % 100
    "{cents / 100}." + if rest < 10 { "0{rest}" } else { "{rest}" } + " EUR"
}

test "money" {
    assert text(1234) == "12.34 EUR"
    assert text(5) == "0.05 EUR"
}
