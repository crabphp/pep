// A struct with 195 fields or more cannot be read from JSON, nor from a row: the compiler dies.
//
// What happens: "PHP Fatal error: Uncaught LogicException: runtime:1268: This is nested too deeply. Split it up."
// with a trace of PHP, out of `pep run`; `pep check` finds nothing wrong. What should happen: it works, as
// json.write of the same struct does, or `pep check` says at the struct that it has too many fields.
//
// The function that reads the struct is written with an `else if` for each field (Runtime.php), and the parser
// allows 200 of anything inside each other. 194 fields are fine.
//
// Run it: php bin/pep run tests/found/02-json-of-many-fields.pep
// Found by: php tests/broken.php 2 25000 compiler (its programs have changed since)
struct Row {
    f1: int = 1, f2: int = 2, f3: int = 3, f4: int = 4, f5: int = 5, f6: int = 6, f7: int = 7, f8: int = 8, f9: int = 9, f10: int = 10, f11: int = 11, f12: int = 12, f13: int = 13
    f14: int = 14, f15: int = 15, f16: int = 16, f17: int = 17, f18: int = 18, f19: int = 19, f20: int = 20, f21: int = 21, f22: int = 22, f23: int = 23, f24: int = 24, f25: int = 25, f26: int = 26
    f27: int = 27, f28: int = 28, f29: int = 29, f30: int = 30, f31: int = 31, f32: int = 32, f33: int = 33, f34: int = 34, f35: int = 35, f36: int = 36, f37: int = 37, f38: int = 38, f39: int = 39
    f40: int = 40, f41: int = 41, f42: int = 42, f43: int = 43, f44: int = 44, f45: int = 45, f46: int = 46, f47: int = 47, f48: int = 48, f49: int = 49, f50: int = 50, f51: int = 51, f52: int = 52
    f53: int = 53, f54: int = 54, f55: int = 55, f56: int = 56, f57: int = 57, f58: int = 58, f59: int = 59, f60: int = 60, f61: int = 61, f62: int = 62, f63: int = 63, f64: int = 64, f65: int = 65
    f66: int = 66, f67: int = 67, f68: int = 68, f69: int = 69, f70: int = 70, f71: int = 71, f72: int = 72, f73: int = 73, f74: int = 74, f75: int = 75, f76: int = 76, f77: int = 77, f78: int = 78
    f79: int = 79, f80: int = 80, f81: int = 81, f82: int = 82, f83: int = 83, f84: int = 84, f85: int = 85, f86: int = 86, f87: int = 87, f88: int = 88, f89: int = 89, f90: int = 90, f91: int = 91
    f92: int = 92, f93: int = 93, f94: int = 94, f95: int = 95, f96: int = 96, f97: int = 97, f98: int = 98, f99: int = 99, f100: int = 100, f101: int = 101, f102: int = 102, f103: int = 103, f104: int = 104
    f105: int = 105, f106: int = 106, f107: int = 107, f108: int = 108, f109: int = 109, f110: int = 110, f111: int = 111, f112: int = 112, f113: int = 113, f114: int = 114, f115: int = 115, f116: int = 116, f117: int = 117
    f118: int = 118, f119: int = 119, f120: int = 120, f121: int = 121, f122: int = 122, f123: int = 123, f124: int = 124, f125: int = 125, f126: int = 126, f127: int = 127, f128: int = 128, f129: int = 129, f130: int = 130
    f131: int = 131, f132: int = 132, f133: int = 133, f134: int = 134, f135: int = 135, f136: int = 136, f137: int = 137, f138: int = 138, f139: int = 139, f140: int = 140, f141: int = 141, f142: int = 142, f143: int = 143
    f144: int = 144, f145: int = 145, f146: int = 146, f147: int = 147, f148: int = 148, f149: int = 149, f150: int = 150, f151: int = 151, f152: int = 152, f153: int = 153, f154: int = 154, f155: int = 155, f156: int = 156
    f157: int = 157, f158: int = 158, f159: int = 159, f160: int = 160, f161: int = 161, f162: int = 162, f163: int = 163, f164: int = 164, f165: int = 165, f166: int = 166, f167: int = 167, f168: int = 168, f169: int = 169
    f170: int = 170, f171: int = 171, f172: int = 172, f173: int = 173, f174: int = 174, f175: int = 175, f176: int = 176, f177: int = 177, f178: int = 178, f179: int = 179, f180: int = 180, f181: int = 181, f182: int = 182
    f183: int = 183, f184: int = 184, f185: int = 185, f186: int = 186, f187: int = 187, f188: int = 188, f189: int = 189, f190: int = 190, f191: int = 191, f192: int = 192, f193: int = 193, f194: int = 194, f195: int = 195
}

let row: Row = json.read("\{\}")?
print(row.f1)
