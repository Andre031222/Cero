from cero import json, servidor

servidor() \
    .get("/", lambda p: {"hola": "mundo"}) \
    .get("/saludo/{nombre}", lambda p: {"saludo": "hola, " + p.variable("nombre")}) \
    .post("/eco", lambda p: json(p.json())) \
    .escuchar()
