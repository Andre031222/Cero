package cero

type CabecerasDeSeguridad struct {
	Enmarcado string
	CSP       string
	HSTS      string
}

func CabecerasPorDefecto() CabecerasDeSeguridad {
	return CabecerasDeSeguridad{
		Enmarcado: "DENY",
		HSTS:      "max-age=31536000; includeSubDomains",
	}
}

func (c CabecerasDeSeguridad) para(segura bool) [][2]string {
	lista := [][2]string{
		{"X-Content-Type-Options", "nosniff"},
		{"Referrer-Policy", "strict-origin-when-cross-origin"},
		{"Permissions-Policy", "camera=(), microphone=(), geolocation=()"},
	}
	if c.Enmarcado != "" {
		lista = append(lista, [2]string{"X-Frame-Options", c.Enmarcado})
	}
	if segura && c.HSTS != "" {
		lista = append(lista, [2]string{"Strict-Transport-Security", c.HSTS})
	}
	if c.CSP != "" {
		lista = append(lista, [2]string{"Content-Security-Policy", c.CSP})
	}
	return lista
}
