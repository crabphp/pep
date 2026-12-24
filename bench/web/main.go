package main

import (
	"encoding/json"
	"fmt"
	"log"
	"net/http"
)

type Message struct {
	Message string `json:"message"`
}

type Product struct {
	ID    int      `json:"id"`
	Name  string   `json:"name"`
	Price int      `json:"price"`
	Tags  []string `json:"tags"`
}

type NewProduct struct {
	Name  string   `json:"name"`
	Price int      `json:"price"`
	Tags  []string `json:"tags"`
}

func write(w http.ResponseWriter, status int, value any) {
	body, err := json.Marshal(value)
	if err != nil {
		http.Error(w, err.Error(), 500)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	w.Write(body)
}

func products() []Product {
	all := make([]Product, 0, 20)
	for i := 1; i <= 20; i++ {
		all = append(all, Product{i, fmt.Sprintf("Product number %d", i), i * 199, []string{"new", fmt.Sprintf("category %d", i%5)}})
	}
	return all
}

func main() {
	http.HandleFunc("GET /hello", func(w http.ResponseWriter, r *http.Request) {
		write(w, 200, Message{"Hello, world"})
	})
	http.HandleFunc("GET /products", func(w http.ResponseWriter, r *http.Request) {
		write(w, 200, products())
	})
	http.HandleFunc("POST /products", func(w http.ResponseWriter, r *http.Request) {
		input := NewProduct{Tags: []string{}}
		if err := json.NewDecoder(r.Body).Decode(&input); err != nil {
			http.Error(w, err.Error(), 422)
			return
		}
		if len(input.Name) < 1 || len(input.Name) > 100 {
			http.Error(w, "name is empty or too long", 422)
			return
		}
		if input.Price < 1 {
			http.Error(w, "price is too low", 422)
			return
		}
		write(w, 201, Product{21, input.Name, input.Price, input.Tags})
	})
	log.Fatal(http.ListenAndServe("127.0.0.1:18402", nil))
}
