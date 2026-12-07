-- Datos SOLO en la BD master (la BD destino nace vacía y se llena con la migración).
-- Se deshabilita el trigger de prueba durante la siembra manual (mismo patrón que la API).
ALTER TABLE "mod_datosmaestros"."nom_pais" DISABLE TRIGGER ALL;

INSERT INTO "mod_datosmaestros"."nom_pais" ("idpais","nombrepais","codigopais","siglas","fechainicio","nacionalidad") VALUES
  (1, 'Cuba',    'CUB', 'CU', '2026-01-01', 'Cubana'),
  (2, 'Mexico',  'MEX', 'MX', '2026-01-01', 'Mexicana'),
  (3, 'Espana',  'ESP', 'ES', '2026-01-01', 'Espanola');

ALTER TABLE "mod_datosmaestros"."nom_pais" ENABLE TRIGGER ALL;

INSERT INTO "mod_estructuracomp"."nom_filaestruc" ("idfila","nombre") VALUES (100, 'Fila comun de prueba');

INSERT INTO "mod_datosmaestros"."nom_moneda" ("idmoneda","codigoiso","nombremoneda","codigo","organizacion","simbolo","presicion","factorredondeo","idpais") VALUES
  (9900000001, 'CUP', 'Peso cubano',     'CUP', NULL, '$', 2, 0.01, 1),
  (9900000002, 'MXN', 'Peso mexicano',   'MXN', NULL, '$', 2, 0.01, 2);

INSERT INTO "mod_datosmaestros"."nom_marca" ("idmarca","denominacion","estado","fechainicio") VALUES
  (1000295, 'Marca Uno', 1, '2026-01-01'),
  (1000296, 'Marca Dos', 1, '2026-01-01');

INSERT INTO "mod_datosmaestros"."nom_naturaleza" ("idnaturaleza","denominacion","idpadre","estado","version","fechainicio") VALUES
  (1000001, 'Naturaleza raiz', NULL, 1, 0, '2026-01-01'),
  (1000002, 'Hija de raiz',   1000001, 1, 0, '2026-01-02'),
  (1000003, 'Nieta de raiz', 1000002, 1, 0, '2026-01-03');

INSERT INTO "mod_datosmaestros"."dat_marcanaturaleza" ("idmarca","idnaturaleza") VALUES
  (1000295, 1000001),
  (1000295, 1000002),
  (1000296, 1000003);

INSERT INTO "mod_datosmaestros"."nom_subsistema" ("idsubsistema","denominacion","uri") VALUES
  (1, 'Datos maestros', '/datos-maestros');

INSERT INTO "mod_datosmaestros"."dat_monedaentidad" ("idmonedaentidad","idmoneda","tipomoneda","idestructuracomun","dualidad") VALUES
  (1, 9900000001, 0, 100, 0),
  (2, 9900000002, 0, 100, 1);

SELECT setval('"mod_datosmaestros".sec_idpais_seq',      3,        true);
SELECT setval('"mod_datosmaestros".sec_nommoneda_seq',  9900000002, true);
SELECT setval('"mod_datosmaestros".sec_nommarca_seq',   1000296,  true);
SELECT setval('"mod_datosmaestros".sec_naturaleza_seq', 1000003,  true);
SELECT setval('"mod_datosmaestros".sec_datmoneda_seq',   2,        true);
