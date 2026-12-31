// What a login needs: hashes of passwords, tokens that nobody can guess, and
// texts that nobody else can sign.

// A hash to keep in place of the password. It is bcrypt, as `password_hash` of
// PHP makes it, and takes about 0.4 seconds on purpose: whoever steals
// the hashes needs that long for each guess. Only the first 72 bytes count.
// The cost can be 10 to 20, and each one more takes twice as long.
fn crypto.hashPassword(password: string, cost: int = 12): string {
    if cost < 10 || cost > 20 { @stop(@place(@word("")), @word("The cost of a password hash can be 10 to 20, and this one is {cost}. Less is too easy to guess, and `pep test` uses the lowest cost by itself.")) }
    // TEST: if true { return @crypto_hash(password, 4) }
    @crypto_hash(password, cost)
}

// Whether this is the password that the hash was made of. Hashes that PHP made with bcrypt are fine too.
fn crypto.checkPassword(password: string, hash: string): bool {
    if hash.startsWith("$argon2") { @stop(@place(@word("")), @word("This hash was made with Argon2, and Pep knows only bcrypt.")) }
    if hash.len != 60 || !(hash.startsWith("$2y$") || hash.startsWith("$2b$") || hash.startsWith("$2a$")) { return false }
    let cost = @crypto_cost(hash)
    if cost < 4 || cost > 31 { return false }
    for i in 7..29 { if @bcrypt_letter(@load_byte(@word(hash) + 16 + i)) < 0 { return false } }
    crypto.same(@bcrypt(password, hash), hash)
}

// 43 letters, digits, `-` and `_`, of 32 random bytes: for a session or a link in a mail.
fn crypto.token(): string { @crypto_letters(@crypto_bytes(32), 32, @word("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_")) }

// Any number from the first to the last, both included.
fn crypto.random(first: int, last: int): int {
    if last < first { @stop(@place(@word("")), @word("crypto.random needs the smaller number first.")) }
    if first <= 0 && last >= first + 9223372036854775807 {
        // More than half of all numbers, which `count` below cannot hold: any 64 bits, until they are one of them.
        while true {
            let number = @crypto_word()
            if number >= first && number <= last { return number }
        }
    }
    let count = last - first + 1
    // Those at the end that do not fill a whole round would make some numbers come more often.
    let limit = 9223372036854775807 / count * count
    while true {
        let number = @shift_right(@crypto_word(), 1)
        if number < limit { return first + number % count }
    }
}

// So many characters by chance, each of `letters` as likely as any other: for a short link, a voucher or a code in a mail. A short one can be found
// by trying, which a crypto.token cannot.
fn crypto.code(length: int, letters: string = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789"): string {
    let all = letters.chars()
    if length < 1 || length > 1000 { @stop(@place(@word("")), @word("The length of `crypto.code` can be 1 to 1000. This one is {length}.")) }
    if all.len < 2 { @stop(@place(@word("")), @word("`crypto.code` chooses from the letters that it gets, and needs at least two.")) }
    (0..length).map(fn(_) { all[crypto.random(0, all.len - 1)] }).join("")
}

// 64 hexadecimal digits.
fn crypto.sha256(text: string): string { @crypto_hex(@sha256(@word(text) + 16, text.len), 32) }

// HMAC-SHA256: only who has the key can make this for a text. Compare with crypto.same.
fn crypto.sign(text: string, key: string): string {
    let block = @scratch(64)
    @fill(block, 0, 64)
    if key.len > 64 { @copy(block, @sha256(@word(key) + 16, key.len), 32) } else { @copy(block, @word(key) + 16, key.len) }
    let inner = @scratch(64 + text.len)
    let outer = @scratch(96)
    for i in 0..64 {
        @store_byte(inner + i, @xor(@load_byte(block + i), 54))
        @store_byte(outer + i, @xor(@load_byte(block + i), 92))
    }
    @copy(inner + 64, @word(text) + 16, text.len)
    @copy(outer + 64, @sha256(inner, 64 + text.len), 32)
    @crypto_hex(@sha256(outer, 96), 32)
}

// Whether two texts are the same, in a time that does not tell how much of them is.
fn crypto.same(a: string, b: string): bool {
    if a.len != b.len { return false }
    let mut difference = 0
    for i in 0..a.len { difference = @or(difference, @xor(@load_byte(@word(a) + 16 + i), @load_byte(@word(b) + 16 + i))) }
    difference == 0
}

// 64 bits of them, and their place given back.
fn @crypto_word(): int {
    let mark = @get(0)
    let word = @load(@crypto_bytes(8))
    @set(0, mark)
    word
}

fn @crypto_bytes(count: int): int {
    let bytes = @scratch(count + 7)
    // getrandom: it cannot fail for so little, and gives all of it.
    @syscall(318, bytes, count, 0, 0, 0, 0)
    bytes
}

fn @crypto_hex(from: int, count: int): string { @value(@hex_text(from, count)) }

// Base64 with letters of its own, and nothing to fill up the end.
fn @crypto_letters(from: int, count: int, letters: int): string { @value(@base64_letters(from, count, letters, 0)) }

fn @crypto_cost(hash: string): int {
    let place = @word(hash) + 16
    let tens = @load_byte(place + 4) - 48
    let ones = @load_byte(place + 5) - 48
    if tens < 0 || tens > 9 || ones < 0 || ones > 9 || @load_byte(place + 6) != 36 { -1 } else { tens * 10 + ones }
}

// bcrypt: the cipher Blowfish, with a start that is slow to work out.

fn @bcrypt_letter(byte: int): int {
    if byte == 46 { 0 } else if byte == 47 { 1 } else if byte >= 65 && byte <= 90 { byte - 63 } else if byte >= 97 && byte <= 122 { byte - 69 } else if byte >= 48 && byte <= 57 { byte + 6 } else { -1 }
}

// The hash of a password, with the cost and the salt that are at the start of another one.
fn @bcrypt(password: string, like: string): string {
    // 18 words that go in between, and then four tables of 256. Each word has 32 bits and takes 8 bytes.
    let state = @scratch(8336)
    let start = @word("243f6a8885a308d313198a2e03707344a4093822299f31d0082efa98ec4e6c89452821e638d01377be5466cf34e90c6cc0ac29b7c97c50dd3f84d5b5b54709179216d5d98979fb1bd1310ba698dfb5ac2ffd72dbd01adfb7b8e1afed6a267e96ba7c9045f12c7f9924a19947b3916cf70801f2e2858efc16636920d871574e69a458fea3f4933d7e0d95748f728eb658718bcd5882154aee7b54a41dc25a59b59c30d5392af26013c5d1b023286085f0ca417918b8db38ef8e79dcb0603a180e6c9e0e8bb01e8a3ed71577c1bd314b2778af2fda55605c60e65525f3aa55ab945748986263e8144055ca396a2aab10b6b4cc5c341141e8cea15486af7c72e993b3ee1411636fbc2a2ba9c55d741831f6ce5c3e169b87931eafd6ba336c24cf5c7a325381289586773b8f48986b4bb9afc4bfe81b6628219361d809ccfb21a991487cac605dec8032ef845d5de98575b1dc262302eb651b8823893e81d396acc50f6d6ff383f442392e0b4482a484200469c8f04a9e1f9b5e21c66842f6e96c9a670c9c61abd388f06a51a0d2d8542f68960fa728ab5133a36eef0b6c137a3be4ba3bf0507efb2a98a1f1651d39af017666ca593e82430e888cee8619456f9fb47d84a5c33b8b5ebee06f75d885c12073401a449f56c16aa64ed3aa62363f77061bfedf72429b023d37d0d724d00a1248db0fead349f1c09b075372c980991b7b25d479d8f6e8def7e3fe501ab6794c3b976ce0bd04c006bac1a94fb6409f60c45e5c9ec2196a246368fb6faf3e6c53b51339b2eb3b52ec6f6dfc511f9b30952ccc814544af5ebd09bee3d004de334afd660f2807192e4bb3c0cba85745c8740fd20b5f39b9d3fbdb5579c0bd1a60320ad6a100c6402c7279679f25fefb1fa3cc8ea5e9f8db3222f83c7516dffd616b152f501ec8ad0552ab323db5fafd23876053317b483e00df829e5c57bbca6f8ca01a87562edf1769dbd542a8f6287effc3ac6732c68c4f5573695b27b0bbca58c8e1ffa35db8f011a010fa3d98fd2183b84afcb56c2dd1d35b9a53e479b6f84565d28e49bc4bfb9790e1ddf2daa4cb7e3362fb1341cee4c6e8ef20cada36774c01d07e9efe2bf11fb495dbda4dae909198eaad8e716b93d5a0d08ed1d0afc725e08e3c5b2f8e7594b78ff6e2fbf2122b648888b812900df01c4fad5ea0688fc31cd1cff191b3a8c1ad2f2f2218be0e1777ea752dfe8b021fa1e5a0cc0fb56f74e818acf3d6ce89e299b4a84fe0fd13e0b77cc43b81d2ada8d9165fa2668095770593cc7314211a1477e6ad206577b5fa86c75442f5fb9d35cfebcdaf0c7b3e89a0d6411bd3ae1e7e4900250e2d2071b35e226800bb57b8e0af2464369bf009b91e5563911d59dfa6aa78c14389d95a537f207d5ba202e5b9c5832603766295cfa911c819684e734a41b3472dca7b14a94a1b5100529a532915d60f573fbc9bc6e42b60a47681e6740008ba6fb5571be91ff296ec6b2a0dd915b6636521e7b9f9b6ff34052ec585566453b02d5da99f8fa108ba47996e85076a4b7a70e9b5b32944db75092ec4192623ad6ea6b049a7df7d9cee60b88fedb266ecaa8c71699a17ff5664526cc2b19ee1193602a575094c29a0591340e4183a3e3f54989a5b429d656b8fe4d699f73fd6a1d29c07efe830f54d2d38e6f0255dc14cdd20868470eb266382e9c6021ecc5e09686b3f3ebaefc93c9718146b6a70a1687f358452a0e286b79c5305aa5007373e07841c7fdeae5c8e7d44ec5716f2b8b03ada37f0500c0df01c1f040200b3ffae0cf51a3cb574b225837a58dc0921bdd19113f97ca92ff69432477322f547013ae5e58137c2dadcc8b576349af3dda7a94461460fd0030eecc8c73ea4751e41e238cd993bea0e2f3280bba1183eb3314e548b384f6db9086f420d03f60a04bf2cb8129024977c795679b072bcaf89afde9a771fd9930810b38bae12dccf3f2e5512721f2e6b7124501adde69f84cd877a5847187408da17bc9f9abce94b7d8cec7aec3adb851dfa63094366c464c3d2ef1c18473215d908dd433b3724c2ba1612a14d432a65c45150940002133ae4dd71dff89e10314e5581ac77d65f11199b043556f1d7a3c76b3c11183b5924a509f28fe6ed97f1fbfa9ebabf2c1e153c6e86e34570eae96fb1860e5e0a5a3e2ab3771fe71c4e3d06fa2965dcb999e71d0f803e89d65266c8252e4cc9789c10b36ac6150eba94e2ea78a5fc3c531e0a2df4f2f74ea7361d2b3d1939260f19c279605223a708f71312b6ebadfe6eeac31f66e3bc4595a67bc883b17f37d1018cff28c332ddefbe6c5aa56558218568ab9802eecea50fdb2f953b2aef7dad5b6e2f841521b62829076170ecdd4775619f151013cca830eb61bd960334fe1eaa0363cfb5735c904c70a239d59e9e0bcbaade14eecc86bc60622ca79cab5cabb2f3846e648b1eaf19bdf0caa02369b9655abb5040685a323c2ab4b3319ee9d5c021b8f79b540b19875fa09995f7997e623d7da8f837889a97e32d7711ed935f166812810e358829c7e61fd696dedfa17858ba9957f584a51b2272639b83c3ff1ac24696cdb30aeb532e30548fd948e46dbc312858ebf2ef34c6ffeafe28ed61ee7c3c735d4a14d9e864b7e342105d14203e13e045eee2b6a3aaabeadb6c4f15facb4fd0c742f442ef6abbb5654f3b1d41cd2105d81e799e86854dc7e44b476a3d816250cf62a1f25b8d2646fc8883a0c1c7b6a37f1524c369cb749247848a0b5692b285095bbf00ad19489d1462b17423820e0058428d2a0c55f5ea1dadf43e233f70613372f0928d937e41d65fecf16c223bdb7cde3759cbee74604085f2a7ce77326ea607808419f8509ee8efd85561d99735a969a7aac50c06c25a04abfc800bcadc9e447a2ec3453484fdd567050e1e9ec9db73dbd3105588cd675fda79e3674340c5c43465713e38d83d28f89ef16dff20153e21e78fb03d4ae6e39f2bdb83adf7e93d5a68948140f7f64c261c94692934411520f77602d4f7bcf46b2ed4a20068d40824713320f46a43b7d4b7500061af1e39f62e9724454614214f74bf8b88404d95fc1d96b591af70f4ddd366a02f45bfbc09ec03bd97857fac6dd031cb850496eb27b355fd3941da2547e6abca0a9a28507825530429f40a2c86dae9b66dfb68dc1462d7486900680ec0a427a18dee4f3ffea2e887ad8cb58ce0067af4d6b6aace1e7cd3375fecce78a399406b2a4220fe9e35d9f385b9ee39d7ab3b124e8b1dc9faf74b6d185626a36631eae397b23a6efa74dd5b43326841e7f7ca7820fbfb0af54ed8feb397454056acba48952755533a3a20838d87fe6ba9b7d096954b55a867bca1159a58cca9296399e1db33a62a4a563f3125f95ef47e1c9029317cfdf8e80204272f7080bb155c05282ce395c11548e4c66d2248c1133fc70f86dc07f9c9ee41041f0f404779a45d886e17325f51ebd59bc0d1f2bcc18f41113564257b7834602a9c60dff8e8a31f636c1b0e12b4c202e1329eaf664fd1cad181156b2395e0333e92e13b240b62eebeb92285b2a20ee6ba0d99de720c8c2da2f728d012784595b794fd647d0862e7ccf5f05449a36f877d48fac39dfd27f33e8d1e0a476341992eff743a6f6eabf4f8fd37a812dc60a1ebddf8991be14cdb6e6b0dc67b55106d672c372765d43bdcd0e804f1290dc7cc00ffa3b5390f92690fed0b667b9ffbcedb7d9ca091cf0bd9155ea3bb132f88515bad247b9479bf763bd6eb37392eb3cc1159798026e297f42e312d6842ada7c66a2b3b12754ccc782ef11c6a124237b79251e706a1bbe64bfb63501a6b101811caedfa3d25bdd8e2e1c3c9444216590a121386d90cec6ed5abea2a64af674eda86a85fbebfe98864e4c3fe9dbc8057f0f7c08660787bf86003604dd1fd8346f6381fb07745ae04d736fccc83426b33f01eab71b08041873c005e5f77a057bebde8ae2455464299bf582e614e58f48ff2ddfda2f474ef388789bdc25366f9c3c8b38e74b475f25546fcd9b97aeb26618b1ddf84846a0e79915f95e2466e598e20b457708cd55591c902de4cb90bace1bb8205d011a862487574a99eb77f19b6e0a9dc09662d09a1c4324633e85a1f0209f0be8c4a99a0251d6efe101ab93d1d0ba5a4dfa186f20f2868f169dcb7da83573906fea1e2ce9b4fcd7f5250115e01a70683faa002b5c40de6d0279af88c27773f8641c3604c0661a806b5f0177a28c0f586e0006058aa30dc7d6211e69ed72338ea6353c2dd94c2c21634bbcbee5690bcb6deebfc7da1ce591d766f05e4094b7c018839720a3d7c927c2486e3725f724d9db91ac15bb4d39eb8fced54557808fca5b5d83d7cd34dad0fc41e50ef5eb161e6f8a28514d96c51133c6fd5c7e756e14ec4362abfceddc6c837d79a323492638212670efa8e406000e03a39ce37d3faf5cfabc277375ac52d1b5cb0679e4fa33742d382274099bc9bbed5118e9dbf0f7315d62d1c7ec700c47bb78c1b6b21a19045b26eb1be6a366eb45748ab2fbc946e79c6a376d26549c2c8530ff8ee468dde7dd5730a1d4cd04dc62939bbdba9ba4650ac9526e8be5ee304a1fad5f06a2d519a63ef8ce29a86ee22c089c2b843242ef6a51e03aa9cf2d0a483c061ba9be96a4d8fe51550ba645bd62826a2f9a73a3ae14ba99586ef5562e9c72fefd3f752f7da3f046f6977fa0a5980e4a91587b086019b09e6ad3b3ee593e990fd5a9e34d7972cf0b7d9022b8b5196d5ac3a017da67dd1cf3ed67c7d2d281f9f25cfadf2b89b5ad6b4725a88f54ce029ac71e019a5e647b0acfded93fa9be8d3c48d283b57ccf8d5662979132e28785f0191ed756055f7960e44e3d35e8c15056dd488f46dba03a161250564f0bdc3eb9e153c9057a297271aeca93a072a1b3f6d9b1e6321f5f59c66fb26dcf3197533d928b155fdf5035634828aba3cbb28517711c20ad9f8abcc5167ccad925f4de817513830dc8e379d58629320f991ea7a90c2fb3e7bce5121ce64774fbe32a8b6e37ec3293d4648de53696413e680a2ae0810dd6db22469852dfd09072166b39a460a6445c0dd586cdecf1c20c8ae5bbef7dd1b588d40ccd2017f6bb4e3bbdda26a7e3a59ff453e350a44bcb4cdd572eacea8fa6484bb8d6612aebf3c6f47d29be463542f5d9eaec2771bf64e6370740e0d8de75b1357f8721671af537d5d4040cb084eb4e2cc34d2466a0115af84e1b0042895983a1d06b89fb4ce6ea0486f3f3b823520ab82011a1d4b277227f8611560b1e7933fdcbb3a792b344525bda08839e151ce794b2f32c9b7a01fbac9e01cc87ebcc7d1f6cf0111c3a1e8aac71a908749d44fbd9ad0dadecbd50ada380339c32ac69136678df9317ce0b12b4ff79e59b743f5bb3af2d519ff27d9459cbf97222c15e6fc2a0f91fc719b941525fae59361ceb69cebc2a8645912baa8d1b6c1075ee3056a0c10d25065cb03a442e0ec6e0e1698db3b4c98a0be3278e9649f1f9532e0d392dfd3a0342b8971f21e1b0a74414ba3348cc5be7120c37632d8df359f8d9b992f2ee60b6f470fe3f11de54cda541edad891ce6279cfcd3e7e6f1618b166fd2c1d05848fd2c5f6fb2299f523f357a632762393a8353156cccd02acf081625a75ebb56e16369788d273ccde96629281b949d04c50901b71c65614e6c6c7bd327a140a45e1d006c3f27b9ac9aa53fd62a80f00bb25bfe235bdd2f671126905b2040222b6cbcf7ccd769c2b53113ec01640e3d338abbd602547adf0ba38209cf746ce7677afa1c52075606085cbfe4e8ae88dd87aaaf9b04cf9aa7e1948c25c02fb8a8c01c36ae4d6ebe1f990d4f869a65cdea03f09252dc208e69fb74e6132ce77e25b578fdfe33ac372e6") + 16
    for i in 0..1042 { @store(state + i * 8, @hex_four(start + i * 8)) }
    // The password and a zero, again and again, as 18 words.
    let key = @scratch(144)
    let length = password.len + 1
    let mut at = 0
    for i in 0..18 {
        let mut word = 0
        for j in 0..4 {
            word = word * 256 + if at < length - 1 { @load_byte(@word(password) + 16 + at) } else { 0 }
            at += 1
            if at == length { at = 0 }
        }
        @store(key + i * 8, word)
    }
    // The salt: 16 bytes in 22 letters. As four words, and as 18 like the key.
    let bytes = @scratch(24)
    for i in 0..16 {
        let bit = i * 8
        let place = @word(like) + 23 + bit / 6
        let both = @bcrypt_letter(@load_byte(place)) * 64 + @bcrypt_letter(@load_byte(place + 1))
        @store_byte(bytes + i, @and(@shift_right(both, 4 - bit % 6), 255))
    }
    let salt = @scratch(144)
    for i in 0..18 { @store(salt + i * 8, @load_four(bytes + i % 4 * 4)) }
    let nothing = @scratch(144)
    @fill(nothing, 0, 144)
    @bcrypt_mix(state, key, salt)
    for round in 0..@double(1, @crypto_cost(like)) {
        @bcrypt_mix(state, key, nothing)
        @bcrypt_mix(state, salt, nothing)
        // About three milliseconds: then others have their turn.
        if round % 32 == 31 { @task_turn() }
    }
    // "OrpheanBeholderScryDoubt", locked 64 times.
    let text = @word("OrpheanBeholderScryDoubt") + 16
    let result = @scratch(24)
    let pair = @scratch(16)
    for i in 0..3 {
        @store(pair, @load_four(text + i * 8))
        @store(pair + 8, @load_four(text + i * 8 + 4))
        for j in 0..64 { @bcrypt_lock(state, pair) }
        @store_four(result + i * 8, @load(pair))
        @store_four(result + i * 8 + 4, @load(pair + 8))
    }
    let head: string = @value(@part(@word(like), 0, 29))
    head + @crypto_letters(result, 23, @word("./ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789"))
}

// Mixes a key into the state, and then the state with itself and the salt.
fn @bcrypt_mix(state: int, key: int, salt: int) {
    for i in 0..18 { @store(state + i * 8, @xor(@load(state + i * 8), @load(key + i * 8))) }
    let pair = @scratch(16)
    @store(pair, 0)
    @store(pair + 8, 0)
    let mut at = 0
    while at < 1042 {
        let half = at / 2 % 2 * 16
        @store(pair, @xor(@load(pair), @load(salt + half)))
        @store(pair + 8, @xor(@load(pair + 8), @load(salt + half + 8)))
        @bcrypt_lock(state, pair)
        @store(state + at * 8, @load(pair))
        @store(state + at * 8 + 8, @load(pair + 8))
        at += 2
    }
}

// Blowfish itself, for two words. Two of its 16 rounds at a time, so that they need not change places.
fn @bcrypt_lock(state: int, pair: int) {
    let mut left = @load(pair)
    let mut right = @load(pair + 8)
    let mut place = state
    let end = state + 128
    while place < end {
        left = @xor(left, @load(place))
        right = @xor(right, @and(@xor(@load(state + 144 + @and(@shift_right(left, 21), 2040)) + @load(state + 2192 + @and(@shift_right(left, 13), 2040)), @load(state + 4240 + @and(@shift_right(left, 5), 2040))) + @load(state + 6288 + @and(@double(left, 3), 2040)), 4294967295))
        right = @xor(right, @load(place + 8))
        left = @xor(left, @and(@xor(@load(state + 144 + @and(@shift_right(right, 21), 2040)) + @load(state + 2192 + @and(@shift_right(right, 13), 2040)), @load(state + 4240 + @and(@shift_right(right, 5), 2040))) + @load(state + 6288 + @and(@double(right, 3), 2040)), 4294967295))
        place += 16
    }
    @store(pair, @xor(right, @load(state + 136)))
    @store(pair + 8, @xor(left, @load(state + 128)))
}

fn @crypto_hash(password: string, cost: int): string {
    let letters = @word("./ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789")
    @bcrypt(password, "$2y$" + if cost < 10 { "0" } else { "" } + "{cost}$" + @crypto_letters(@crypto_bytes(16), 16, letters))
}

// For protocols that were made long ago and cannot change: STUN and TURN, old mail servers. Nothing new should be built on SHA-1 or MD5.

// HMAC-SHA1 of a text, 40 digits in hexadecimal. A new design takes crypto.sign.
fn crypto.oldHmacSha1(text: string, key: string): string {
    let block = @scratch(64)
    @fill(block, 0, 64)
    if key.len > 64 { @copy(block, @sha1(@word(key) + 16, key.len), 20) } else { @copy(block, @word(key) + 16, key.len) }
    let inner = @scratch(64 + text.len)
    let outer = @scratch(84)
    for i in 0..64 {
        @store_byte(inner + i, @xor(@load_byte(block + i), 54))
        @store_byte(outer + i, @xor(@load_byte(block + i), 92))
    }
    @copy(inner + 64, @word(text) + 16, text.len)
    @copy(outer + 64, @sha1(inner, 64 + text.len), 20)
    @crypto_hex(@sha1(outer, 84), 20)
}

// The MD5 of a text, 32 digits in hexadecimal. It keeps nothing safe: two texts with the same one are easy to make. A new design takes crypto.sha256.
fn crypto.oldMd5(text: string): string {
    let length = text.len
    let size = (length + 72) / 64 * 64
    let blocks = @scratch(size)
    @fill(blocks, 0, size)
    @copy(blocks, @word(text) + 16, length)
    @store_byte(blocks + length, 128)
    @md5_store(blocks + size - 8, @and(length * 8, 4294967295))
    @md5_store(blocks + size - 4, @shift_right(length * 8, 32))
    // The whole part of 2^32 times the sine of 1 to 64.
    let sines = @from_hex(@word("d76aa478e8c7b756242070dbc1bdceeef57c0faf4787c62aa8304613fd469501698098d88b44f7afffff5bb1895cd7be6b901122fd987193a679438e49b40821f61e2562c040b340265e5a51e9b6c7aad62f105d02441453d8a1e681e7d3fbc821e1cde6c33707d6f4d50d87455a14eda9e3e905fcefa3f8676f02d98d2a4c8afffa39428771f6816d9d6122fde5380ca4beea444bdecfa9f6bb4b60bebfbc70289b7ec6eaa127fad4ef308504881d05d9d4d039e6db99e51fa27cf8c4ac5665f4292244432aff97ab9423a7fc93a039655b59c38f0ccc92ffeff47d85845dd16fa87e4ffe2ce6e0a30143144e0811a1f7537e82bd3af2352ad7d2bbeb86d391")) + 16
    // By how much each of the four rounds turns, for its steps in turn.
    let turns = @from_hex(@word("070c111605090e14040b1017060a0f15")) + 16
    let mut h0 = 1732584193
    let mut h1 = 4023233417
    let mut h2 = 2562383102
    let mut h3 = 271733878
    for block in 0..size / 64 {
        let words = blocks + block * 64
        let mut a = h0
        let mut b = h1
        let mut c = h2
        let mut d = h3
        for i in 0..64 {
            let round = i / 16
            let f = if round == 0 { @or(@and(b, c), @and(4294967295 - b, d)) } else if round == 1 { @or(@and(d, b), @and(4294967295 - d, c)) } else if round == 2 { @xor(@xor(b, c), d) } else { @xor(c, @or(b, 4294967295 - d)) }
            let g = if round == 0 { i } else if round == 1 { (5 * i + 1) % 16 } else if round == 2 { (3 * i + 5) % 16 } else { 7 * i % 16 }
            let sum = @and(f + a + @load_four(sines + i * 4) + @md5_load(words + g * 4), 4294967295)
            a = d
            d = c
            c = b
            // To the left by so many is to the right by the rest of 32.
            b = @and(b + @rotate(sum, 32 - @load_byte(turns + round * 4 + i % 4)), 4294967295)
        }
        h0 = @and(h0 + a, 4294967295)
        h1 = @and(h1 + b, 4294967295)
        h2 = @and(h2 + c, 4294967295)
        h3 = @and(h3 + d, 4294967295)
    }
    let hash = @scratch(16)
    @md5_store(hash, h0)
    @md5_store(hash + 4, h1)
    @md5_store(hash + 8, h2)
    @md5_store(hash + 12, h3)
    @crypto_hex(hash, 16)
}

// MD5 has the low byte of a number first.
fn @md5_load(at: int): int { @load_byte(at) + @load_byte(at + 1) * 256 + @load_byte(at + 2) * 65536 + @load_byte(at + 3) * 16777216 }

fn @md5_store(at: int, value: int) {
    for i in 0..4 { @store_byte(at + i, @shift_right(value, i * 8) % 256) }
}

// The CRC-32 of a text, as zip, PNG and the FINGERPRINT of STUN have it: a number of 0 to 4294967295. It finds bytes that were damaged on the way, and keeps
// nothing safe from somebody who wants to change them.
fn crypto.crc32(text: string): int {
    // What each byte does to the sum.
    let table = @scratch(2048)
    for n in 0..256 {
        let mut c = n
        for _ in 0..8 { c = if c % 2 == 1 { @xor(3988292384, @shift_right(c, 1)) } else { @shift_right(c, 1) } }
        @store(table + n * 8, c)
    }
    let mut sum = 4294967295
    let from = @word(text) + 16
    for i in 0..text.len { sum = @xor(@load(table + @xor(sum % 256, @load_byte(from + i)) * 8), @shift_right(sum, 8)) }
    4294967295 - sum
}
