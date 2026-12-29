// Only calculating: which points belong to the Mandelbrot set, and planets that pull at each other.
struct Body { x: float, y: float, z: float, vx: float, vy: float, vz: float, mass: float }

fn mandelbrot(size: int): int {
    let mut inside = 0
    for row in 0..size {
        let ci = 2.0 * row / size - 1
        for column in 0..size {
            let cr = 2.0 * column / size - 1.5
            let mut zr = 0.0
            let mut zi = 0.0
            let mut left = 50
            while left > 0 && zr * zr + zi * zi <= 4 {
                let next = zr * zr - zi * zi + cr
                zi = 2 * zr * zi + ci
                zr = next
                left -= 1
            }
            if left == 0 { inside += 1 }
        }
    }
    inside
}

fn energy(bodies: list<Body>): float {
    let mut sum = 0.0
    for i, a in bodies {
        sum += 0.5 * a.mass * (a.vx * a.vx + a.vy * a.vy + a.vz * a.vz)
        for j in i + 1..bodies.len {
            let b = bodies[j]
            let dx = a.x - b.x
            let dy = a.y - b.y
            let dz = a.z - b.z
            sum -= a.mass * b.mass / (dx * dx + dy * dy + dz * dz).sqrt()
        }
    }
    sum
}

fn planets(steps: int): float {
    let mut bodies = [
        Body { x: 0, y: 0, z: 0, vx: 0, vy: 0, vz: 0, mass: 39.47841760435743 },
        Body { x: 4.841431442464721, y: -1.1603200440274284, z: -0.10362204447112311, vx: 0.606326392995832, vy: 2.81198684491626, vz: -0.02521836165988763, mass: 0.03769367487038949 },
        Body { x: 8.34336671824458, y: 4.124798564124305, z: -0.4035234171143214, vx: -1.0107743461787924, vy: 1.8256623712304119, vz: 0.008415761376584154, mass: 0.011286326131968767 },
        Body { x: 12.894369562139131, y: -15.111151401698631, z: -0.22330757889265573, vx: 1.0827910064415354, vy: 0.8687130181696082, vz: -0.010832637401363636, mass: 0.0017237240570597112 },
        Body { x: 15.379697114850917, y: -25.919314609987964, z: 0.17925877295037118, vx: 0.979090732243898, vy: 0.5946989986476762, vz: -0.034755955504078104, mass: 0.0020336868699246304 },
    ]
    for step in 0..steps {
        for i in 0..5 {
            for j in i + 1..5 {
                let dx = bodies[i].x - bodies[j].x
                let dy = bodies[i].y - bodies[j].y
                let dz = bodies[i].z - bodies[j].z
                let square = dx * dx + dy * dy + dz * dz
                let pull = 0.01 / (square * square.sqrt())
                let mine = bodies[i].mass * pull
                let other = bodies[j].mass * pull
                bodies[i].vx -= dx * other
                bodies[i].vy -= dy * other
                bodies[i].vz -= dz * other
                bodies[j].vx += dx * mine
                bodies[j].vy += dy * mine
                bodies[j].vz += dz * mine
            }
        }
        for i in 0..5 {
            bodies[i].x += 0.01 * bodies[i].vx
            bodies[i].y += 0.01 * bodies[i].vy
            bodies[i].z += 0.01 * bodies[i].vz
        }
    }
    energy(bodies)
}

print(mandelbrot(800))
print(planets(100000))
