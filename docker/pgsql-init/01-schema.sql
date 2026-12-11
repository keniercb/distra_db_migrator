-- ======================================================================
-- Subesquema REAL extraído de mod_datosmaestros.sql (PostgreSQL 13).
-- Incluye: PK simple (nom_pais), PK compuesta (dat_marcanaturaleza),
-- FK internas (incluida autorreferencia nom_naturaleza), FK cross-schema
-- (dat_monedaentidad → mod_estructuracomp), secuencias sec_* y un trigger
-- de prueba que exige que la API deshabilite triggers durante la carga.
-- Se aplica TANTO a la BD master como a la BD destino (docker-compose).
-- ======================================================================
CREATE EXTENSION IF NOT EXISTS ltree;

CREATE SCHEMA IF NOT EXISTS "mod_datosmaestros";
CREATE SCHEMA IF NOT EXISTS "mod_estructuracomp";

CREATE SEQUENCE "mod_datosmaestros"."sec_idpais_seq"
INCREMENT 1 MINVALUE 1 MAXVALUE 100000000000 START 1 CACHE 1;

CREATE SEQUENCE "mod_datosmaestros"."sec_naturaleza_seq"
INCREMENT 1 MINVALUE 1000000 MAXVALUE 1999999 START 1000000 CACHE 1;

CREATE SEQUENCE "mod_datosmaestros"."sec_nommarca_seq"
INCREMENT 1 MINVALUE 1000000 MAXVALUE 1999999 START 1000295 CACHE 1;

CREATE SEQUENCE "mod_datosmaestros"."sec_nommoneda_seq"
INCREMENT 1 MINVALUE 9900000000 MAXVALUE 9999999999 START 9900000000 CACHE 1;

CREATE SEQUENCE "mod_datosmaestros"."sec_datmoneda_seq"
INCREMENT 1 MINVALUE 1 MAXVALUE 99999999 START 1 CACHE 1;

CREATE TABLE "mod_datosmaestros"."nom_pais" (
  "idpais" numeric(19,0) NOT NULL DEFAULT nextval('"mod_datosmaestros".sec_idpais_seq'::regclass),
  "nombrepais" varchar(255) COLLATE "pg_catalog"."default" NOT NULL,
  "codigopais" varchar(3) COLLATE "pg_catalog"."default" NOT NULL,
  "siglas" varchar(10) COLLATE "pg_catalog"."default" NOT NULL,
  "fechafin" date,
  "fechainicio" date NOT NULL DEFAULT now(),
  "nacionalidad" varchar(255) COLLATE "pg_catalog"."default"
);

CREATE TABLE "mod_datosmaestros"."nom_moneda" (
  "idmoneda" numeric(19,0) NOT NULL DEFAULT nextval('"mod_datosmaestros".sec_nommoneda_seq'::regclass),
  "codigoiso" varchar(30) COLLATE "pg_catalog"."default" NOT NULL,
  "nombremoneda" varchar(255) COLLATE "pg_catalog"."default" NOT NULL,
  "codigo" varchar(30) COLLATE "pg_catalog"."default",
  "organizacion" varchar(255) COLLATE "pg_catalog"."default",
  "simbolo" varchar(30) COLLATE "pg_catalog"."default",
  "presicion" numeric(2,0),
  "factorredondeo" numeric(19,6),
  "idpais" numeric(19,0)
);

CREATE TABLE "mod_datosmaestros"."nom_subsistema" (
  "idsubsistema" numeric(19,0) NOT NULL,
  "denominacion" varchar(255) COLLATE "pg_catalog"."default" NOT NULL,
  "uri" varchar(255) COLLATE "pg_catalog"."default" NOT NULL DEFAULT 0
);

CREATE TABLE "mod_datosmaestros"."nom_marca" (
  "denominacion" varchar(255) COLLATE "pg_catalog"."default" NOT NULL,
  "idmarca" numeric(19,0) NOT NULL DEFAULT nextval('"mod_datosmaestros".sec_nommarca_seq'::regclass),
  "estado" numeric(1,0) DEFAULT 1,
  "fechafin" date,
  "fechainicio" date
);

CREATE TABLE "mod_datosmaestros"."nom_naturaleza" (
  "idnaturaleza" numeric(19,0) NOT NULL DEFAULT nextval('"mod_datosmaestros".sec_naturaleza_seq'::regclass),
  "denominacion" varchar(255) COLLATE "pg_catalog"."default",
  "ordenizq" numeric(19,0),
  "ordender" numeric(19,0),
  "idpadre" numeric(19,0),
  "idarbol" numeric(19,0),
  "estado" numeric(1,0) DEFAULT 1,
  "version" numeric(6,0) DEFAULT 0,
  "fechainicio" date,
  "fechafin" date,
  "codigo" varchar(50) COLLATE "pg_catalog"."default",
  "codigocontable" varchar(50) COLLATE "pg_catalog"."default",
  "codigoaux" varchar(50) COLLATE "pg_catalog"."default",
  "naturalezalote" numeric(1,0) DEFAULT 0,
  "parent_path" "public"."ltree",
  "orden" numeric(19,0)
);

CREATE TABLE "mod_datosmaestros"."dat_marcanaturaleza" (
  "idmarca" numeric(19,0) NOT NULL,
  "idnaturaleza" numeric(19,0) NOT NULL
);

CREATE TABLE "mod_datosmaestros"."dat_monedaentidad" (
  "idmonedaentidad" numeric(19,0) NOT NULL DEFAULT nextval(('mod_datosmaestros.sec_datmoneda_seq'::text)::regclass),
  "idmoneda" numeric(19,0) NOT NULL,
  "tipomoneda" numeric(1,0) NOT NULL,
  "idestructuracomun" numeric(19,0) NOT NULL,
  "dualidad" numeric(1,0) DEFAULT 0
);

-- Esquema externo referenciado por la FK cross-schema (precondición de plataforma, §2.2 del diseño)
CREATE TABLE "mod_estructuracomp"."nom_filaestruc" (
  "idfila" numeric(19,0) NOT NULL,
  "nombre" varchar(255) COLLATE "pg_catalog"."default"
);

ALTER TABLE "mod_estructuracomp"."nom_filaestruc" ADD CONSTRAINT "pk_filaestruc" PRIMARY KEY ("idfila");

ALTER TABLE "mod_datosmaestros"."nom_pais" ADD CONSTRAINT "pk_pais" PRIMARY KEY ("idpais");
-- Llave natural de nom_pais: necesaria para la variante ON CONFLICT sin id
-- (omit_columns en config/data_migration.php; ver README §3).
ALTER TABLE "mod_datosmaestros"."nom_pais" ADD CONSTRAINT "uq_pais_codigopais" UNIQUE ("codigopais");
ALTER TABLE "mod_datosmaestros"."nom_moneda" ADD CONSTRAINT "pk_moneda1" PRIMARY KEY ("idmoneda");
ALTER TABLE "mod_datosmaestros"."nom_moneda" ADD CONSTRAINT "fk_pais_moneda" FOREIGN KEY ("idpais") REFERENCES "mod_datosmaestros"."nom_pais" ("idpais") ON DELETE NO ACTION ON UPDATE NO ACTION;
ALTER TABLE "mod_datosmaestros"."nom_subsistema" ADD CONSTRAINT "pk_subsistema" PRIMARY KEY ("idsubsistema");
ALTER TABLE "mod_datosmaestros"."nom_marca" ADD CONSTRAINT "pk_marca" PRIMARY KEY ("idmarca");
ALTER TABLE "mod_datosmaestros"."nom_naturaleza" ADD CONSTRAINT "pk_naturaleza" PRIMARY KEY ("idnaturaleza");
ALTER TABLE "mod_datosmaestros"."nom_naturaleza" ADD CONSTRAINT "fk_naturaleza_naturaleza" FOREIGN KEY ("idpadre") REFERENCES "mod_datosmaestros"."nom_naturaleza" ("idnaturaleza") ON DELETE CASCADE ON UPDATE NO ACTION;
ALTER TABLE "mod_datosmaestros"."dat_marcanaturaleza" ADD CONSTRAINT "pk_marcamodelonaturalezas" PRIMARY KEY ("idmarca", "idnaturaleza");
ALTER TABLE "mod_datosmaestros"."dat_marcanaturaleza" ADD CONSTRAINT "fk_marca_marcanaturalezas" FOREIGN KEY ("idmarca") REFERENCES "mod_datosmaestros"."nom_marca" ("idmarca") ON DELETE CASCADE ON UPDATE NO ACTION;
ALTER TABLE "mod_datosmaestros"."dat_marcanaturaleza" ADD CONSTRAINT "fk_naturaleza_marcanaturalezas" FOREIGN KEY ("idnaturaleza") REFERENCES "mod_datosmaestros"."nom_naturaleza" ("idnaturaleza") ON DELETE CASCADE ON UPDATE NO ACTION;
ALTER TABLE "mod_datosmaestros"."dat_monedaentidad" ADD CONSTRAINT "pk_moneda" PRIMARY KEY ("idmonedaentidad");
ALTER TABLE "mod_datosmaestros"."dat_monedaentidad" ADD CONSTRAINT "fk_filaestruc_monedaentidad" FOREIGN KEY ("idestructuracomun") REFERENCES "mod_estructuracomp"."nom_filaestruc" ("idfila") ON DELETE NO ACTION ON UPDATE NO ACTION;
ALTER TABLE "mod_datosmaestros"."dat_monedaentidad" ADD CONSTRAINT "fk_moneda_monedaentidad" FOREIGN KEY ("idmoneda") REFERENCES "mod_datosmaestros"."nom_moneda" ("idmoneda") MATCH FULL ON DELETE NO ACTION ON UPDATE NO ACTION;

-- Trigger de prueba (patrón real de trigger del dump): si la API no deshabilita
-- triggers durante la migración, este trigger hace fallar la carga (RF-08).
CREATE OR REPLACE FUNCTION "mod_datosmaestros"."f_trg_guardar_pais"() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'TEST: los triggers deben estar deshabilitados durante la migracion';
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER "trg_nom_pais_test" BEFORE INSERT ON "mod_datosmaestros"."nom_pais"
  FOR EACH ROW EXECUTE PROCEDURE "mod_datosmaestros"."f_trg_guardar_pais"();
