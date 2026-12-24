use axum::{Json, Router, http::StatusCode, response::{IntoResponse, Response}, routing::get};
use axum::serve::ListenerExt;
use serde::{Deserialize, Serialize};

#[derive(Serialize)]
struct Message {
    message: String,
}

#[derive(Serialize)]
struct Product {
    id: i64,
    name: String,
    price: i64,
    tags: Vec<String>,
}

#[derive(Deserialize)]
struct NewProduct {
    name: String,
    price: i64,
    #[serde(default)]
    tags: Vec<String>,
}

async fn hello() -> Json<Message> {
    Json(Message { message: "Hello, world".to_string() })
}

async fn products() -> Json<Vec<Product>> {
    Json((1..=20).map(|i| Product {
        id: i,
        name: format!("Product number {i}"),
        price: i * 199,
        tags: vec!["new".to_string(), format!("category {}", i % 5)],
    }).collect())
}

async fn create(Json(input): Json<NewProduct>) -> Response {
    if input.name.is_empty() || input.name.len() > 100 {
        return (StatusCode::UNPROCESSABLE_ENTITY, "name is empty or too long").into_response();
    }
    if input.price < 1 {
        return (StatusCode::UNPROCESSABLE_ENTITY, "price is too low").into_response();
    }
    (StatusCode::CREATED, Json(Product { id: 21, name: input.name, price: input.price, tags: input.tags })).into_response()
}

#[tokio::main]
async fn main() {
    let app = Router::new().route("/hello", get(hello)).route("/products", get(products).post(create));
    let listener = tokio::net::TcpListener::bind("127.0.0.1:18404").await.unwrap();
    axum::serve(listener.tap_io(|stream| { let _ = stream.set_nodelay(true); }), app).await.unwrap();
}
