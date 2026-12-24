import { SQL } from "bun";

const db = new SQL("mysql://bench:bench@127.0.0.1:13306/bench", { max: 10 });

type NewProduct = { name: string; price: number; tags?: string[] };

function products() {
  return Array.from({ length: 20 }, (_, n) => {
    const i = n + 1;
    return { id: i, name: `Product number ${i}`, price: i * 199, tags: ["new", `category ${i % 5}`] };
  });
}

function valid(input: any): input is NewProduct {
  return typeof input === "object" && input !== null
    && typeof input.name === "string" && input.name.length >= 1 && input.name.length <= 100
    && Number.isInteger(input.price) && input.price >= 1
    && (input.tags === undefined || (Array.isArray(input.tags) && input.tags.every((tag: unknown) => typeof tag === "string")));
}

Bun.serve({
  hostname: "127.0.0.1",
  port: 18403,
  reusePort: true,
  development: false,
  routes: {
    "/hello": { GET: () => Response.json({ message: "Hello, world" }) },
    "/products/:id": {
      GET: async (request) => {
        const [product] = await db`select id, name, price, stock from products where id = ${Number(request.params.id)}`;
        return product ? Response.json(product) : new Response("not found", { status: 404 });
      },
    },
    "/categories/:id": {
      GET: async (request) => Response.json(
        await db`select id, name, price, stock from products where category = ${Number(request.params.id)} order by id limit 20`,
      ),
    },
    "/products": {
      GET: () => Response.json(products()),
      POST: async (request) => {
        const input = await request.json().catch(() => null);
        if (!valid(input)) return new Response("invalid", { status: 422 });
        return Response.json({ id: 21, name: input.name, price: input.price, tags: input.tags ?? [] }, { status: 201 });
      },
    },
  },
  fetch: () => new Response("not found", { status: 404 }),
});
