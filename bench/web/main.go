package main

import (
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"net/http"
	"runtime"
	"strconv"

	_ "github.com/go-sql-driver/mysql"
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

type Stored struct {
	ID    int    `json:"id"`
	Name  string `json:"name"`
	Price int    `json:"price"`
	Stock int    `json:"stock"`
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
	db, err := sql.Open("mysql", "bench:bench@tcp(127.0.0.1:13306)/bench")
	if err != nil {
		log.Fatal(err)
	}
	db.SetMaxOpenConns(10 * runtime.GOMAXPROCS(0))
	db.SetMaxIdleConns(10 * runtime.GOMAXPROCS(0))
	one, err := db.Prepare("select id, name, price, stock from products where id = ?")
	if err != nil {
		log.Fatal(err)
	}
	page, err := db.Prepare("select id, name, price, stock from products where category = ? order by id limit 20")
	if err != nil {
		log.Fatal(err)
	}
	http.HandleFunc("GET /products/{id}", func(w http.ResponseWriter, r *http.Request) {
		id, err := strconv.Atoi(r.PathValue("id"))
		if err != nil {
			http.Error(w, "not found", 404)
			return
		}
		var p Stored
		err = one.QueryRowContext(r.Context(), id).Scan(&p.ID, &p.Name, &p.Price, &p.Stock)
		if errors.Is(err, sql.ErrNoRows) {
			http.Error(w, "not found", 404)
			return
		}
		if err != nil {
			http.Error(w, err.Error(), 500)
			return
		}
		write(w, 200, p)
	})
	http.HandleFunc("GET /categories/{id}", func(w http.ResponseWriter, r *http.Request) {
		id, err := strconv.Atoi(r.PathValue("id"))
		if err != nil {
			http.Error(w, "not found", 404)
			return
		}
		rows, err := page.QueryContext(r.Context(), id)
		if err != nil {
			http.Error(w, err.Error(), 500)
			return
		}
		defer rows.Close()
		all := []Stored{}
		for rows.Next() {
			var p Stored
			if err := rows.Scan(&p.ID, &p.Name, &p.Price, &p.Stock); err != nil {
				http.Error(w, err.Error(), 500)
				return
			}
			all = append(all, p)
		}
		write(w, 200, all)
	})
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
