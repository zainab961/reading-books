CREATE TABLE products (
 id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 name text NOT NULL, category text NOT NULL, description text NOT NULL, image text NOT NULL,
 price integer NOT NULL CHECK(price > 0), stock integer NOT NULL CHECK(stock >= 0),
 active boolean NOT NULL DEFAULT true
);
CREATE TABLE orders (
 id text PRIMARY KEY, name text NOT NULL, email text NOT NULL, address text NOT NULL,
 subtotal bigint NOT NULL, tax bigint NOT NULL, items jsonb NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(), notified_at timestamptz
);
INSERT INTO products(name,category,description,image,price,stock) VALUES
 ('She Who Became the Sun','Fantasy','By Shelley Parker-Chan. A young woman takes her brother’s place and pursues a destiny of her own.','images/she-who-became-the-sun.jpg',1499,8),
 ('Witches Steeped in Gold','Fantasy','By Ciannon Smart. Two rival witches form a dangerous alliance to take on a common enemy.','images/witches-steeped-in-gold.jpg',1399,6),
 ('When the Moon Hatched','Fantasy','By Sarah A. Parker. An assassin encounters a king who knows more about her past than she does.','images/when-the-moon-hatched.jpg',1799,5),
 ('Horror Movie','Horror','By Paul Tremblay. A survivor of an unfinished horror film returns for its remake.','images/horror-movie.jpg',1299,7),
 ('’Salem’s Lot','Horror','By Stephen King. A writer returns to his Maine hometown as something sinister takes hold.','images/salems-lot.jpg',1199,0),
 ('The Exorcist','Horror','By William Peter Blatty. A mother seeks help when her daughter begins to change in terrifying ways.','images/the-exorcist.jpg',1399,9),
 ('The River We Remember','Mystery','By William Kent Krueger. A death in a Minnesota river forces a small town to confront its past.','images/the-river-we-remember.jpg',1599,6),
 ('The Author’s Guide to Murder','Mystery','By Beatriz Williams, Lauren Willig, and Karen White. Three writers become suspects when a novelist dies in a Scottish castle.','images/the-authors-guide-to-murder.jpg',1499,4),
 ('The Silent Patient','Mystery','By Alex Michaelides. A psychotherapist tries to learn why a painter stopped speaking after shooting her husband.','images/the-silent-patient.jpg',1299,8),
 ('Dune','Science Fiction','By Frank Herbert. Paul Atreides fights for survival on a desert planet at the center of an empire.','images/dune.jpg',1599,10),
 ('The Hitchhiker’s Guide to the Galaxy','Science Fiction','By Douglas Adams. Arthur Dent escapes Earth’s destruction and finds himself on a strange trip through space.','images/the-hitchhikers-guide-to-the-galaxy.jpg',1199,7),
 ('The Ministry of Time','Science Fiction','By Kaliane Bradley. A civil servant joins an experiment that brings people from the past into the present.','images/the-ministry-of-time.jpg',1699,5);
