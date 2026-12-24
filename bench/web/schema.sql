create table products (id int primary key auto_increment, name varchar(100) not null, price int not null, stock int not null, category int not null, index (category));
insert into products (name, price, stock, category)
with recursive n as (select 1 i union all select i + 1 from n where i < 10000)
select /*+ set_var(cte_max_recursion_depth = 10000) */ concat('Product number ', i), i * 7 % 5000 + 100, i % 300, i % 500 + 1 from n;
